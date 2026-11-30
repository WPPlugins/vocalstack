<?php

declare(strict_types=1);

namespace VocalStack\WP\Vendor\VocalStack\Http;

use WebSocket\Client;
use WebSocket\Exception\ConnectionTimeoutException;
use WebSocket\Exception\HandshakeException;
use WebSocket\Middleware\CloseHandler;

final class WebSocket
{
    public const KIND_TEXT = 'text';
    public const KIND_BINARY = 'binary';
    public const KIND_PING = 'ping';
    public const KIND_PONG = 'pong';
    public const KIND_CLOSE = 'close';

    private const OP_TEXT = 1;
    private const OP_CLOSE = 8;
    private const OP_PING = 9;
    private const OP_PONG = 10;
    private const OP_LOST = -1;
    private const FILL_BYTES = 4 * 1024 * 1024;
    private const SELECT_FAILED_WAIT_S = 0.01;

    private static int $maxMessageBytes = 16 * 1024 * 1024;
    private static ?\Closure $select = null;

    private bool $closed = false;
    private bool $closeFrame = false;
    private string $buf = '';
    private int $pos = 0;
    private int $scan = 0;
    private ?int $partOp = null;
    private string $part = '';
    private ?int $closeCode = null;
    private ?string $closeReason = null;
    private float $heardAt = 0.0;

    private function __construct(private readonly Client $client, private readonly WebSocketTap $tap)
    {
    }

    public static function requireLibrary(): void
    {
        if (!class_exists(Client::class)) {
            throw new \RuntimeException(
                'VocalStack: realtime and event sockets need phrity/websocket: composer require phrity/websocket:^3'
            );
        }
    }

    public static function connect(string $url, array $headers = [], float $timeout = 30.0): self
    {
        self::requireLibrary();
        $tap = new WebSocketTap();
        $client = new Client($url);
        $client->setTimeout($timeout);
        $client->setFrameSize(4 * 1024 * 1024);
        $client->addMiddleware(new CloseHandler());
        $client->addMiddleware($tap);
        foreach ($headers as $name => $value) {
            $client->addHeader($name, $value);
        }
        $client->addHeader('User-Agent', 'vocalstack-php/' . \VocalStack\WP\Vendor\VocalStack\VocalStack::VERSION);
        try {
            $client->connect();
        } catch (HandshakeException $e) {
            $resp = $e->getResponse();
            self::shut($client);
            $after = $resp->getHeaderLine('Retry-After');
            throw new WebSocketRefused($resp->getStatusCode(), $tap->body, $e, $after === '' ? null : $after);
        } catch (ConnectionTimeoutException $e) {
            self::shut($client);
            throw new WebSocketTimeout("the upgrade was not answered within {$timeout}s", 0, $e);
        } catch (\Throwable $e) {
            self::shut($client);
            if ($tap->timedOut()) {
                throw new WebSocketTimeout("the upgrade was not answered within {$timeout}s", 0, $e);
            }
            throw new ConnectionException($e->getMessage(), 0, $e);
        }
        return new self($client, $tap);
    }

    public function closeCode(): ?int
    {
        return $this->closeCode;
    }

    public function closedByFrame(): bool
    {
        return $this->closeFrame;
    }

    public function closeReason(): ?string
    {
        return $this->closeReason;
    }

    public function heardAt(): float
    {
        return $this->heardAt;
    }

    public static function clock(): float
    {
        return hrtime(true) / 1e9;
    }

    public function isOpen(): bool
    {
        return !$this->closed && $this->client->isConnected();
    }

    public function sendText(string $text): bool
    {
        return $this->push(fn () => $this->client->text($text));
    }

    public function sendBinary(string $data): bool
    {
        return $this->push(fn () => $this->client->binary($data));
    }

    public function ping(): bool
    {
        return $this->push(fn () => $this->client->ping());
    }

    public function receive(?float $timeout = null): ?array
    {
        if (!$this->isOpen()) {
            $this->closed = true;
            return [self::KIND_CLOSE, ''];
        }
        $message = $this->pull($timeout);
        if ($message === null) {
            return null;
        }
        [$op, $payload] = $message;
        if ($op === self::OP_LOST) {
            $this->closed = true;
            self::shut($this->client);
            return [self::KIND_CLOSE, ''];
        }
        if ($op === self::OP_CLOSE) {
            $status = strlen($payload) >= 2 ? unpack('n', $payload)[1] : null;
            return $this->closedByPeer($status, (string) substr($payload, 2));
        }
        if ($op === self::OP_PING) {
            $this->push(fn () => $this->client->pong($payload));
            return [self::KIND_PING, $payload];
        }
        if ($op === self::OP_PONG) {
            return [self::KIND_PONG, $payload];
        }
        return [$op === self::OP_TEXT ? self::KIND_TEXT : self::KIND_BINARY, $payload];
    }

    public function closeWaiting(int $room): bool
    {
        if ($this->closed) {
            return true;
        }
        $have = strlen($this->buf) - $this->pos;
        if ($have < $room && $this->readable(0.0) && !$this->fill($room - $have)) {
            return true;
        }
        $this->scan = max($this->scan, $this->pos);
        try {
            while (($head = $this->head($this->scan)) !== null) {
                [$first, $start, $len] = $head;
                if (($first & 0x0f) === self::OP_CLOSE) {
                    return true;
                }
                $this->scan = $start + $len;
            }
        } catch (\Throwable) {
            return true;
        }
        return false;
    }

    public function messages(): \Generator
    {
        while (true) {
            $frame = $this->receive();
            if ($frame === null) {
                continue;
            }
            [$kind, $payload] = $frame;
            if ($kind === self::KIND_CLOSE) {
                return;
            }
            if ($kind !== self::KIND_TEXT) {
                continue;
            }
            try {
                yield json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                yield $payload;
            }
        }
    }

    public function close(int $code = 1000, string $reason = ''): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        try {
            if ($this->client->isConnected() && $this->client->isWritable()) {
                $this->client->close($code, $reason);
                $deadline = microtime(true) + 2.0;
                while (($left = $deadline - microtime(true)) > 0) {
                    $message = $this->pull($left);
                    if ($message === null || $message[0] === self::OP_CLOSE || $message[0] === self::OP_LOST) {
                        break;
                    }
                }
            }
        } catch (\Throwable) {
        }
        self::shut($this->client);
    }

    public function abort(): void
    {
        $this->closed = true;
        self::shut($this->client);
    }

    public function __destruct()
    {
        if (!$this->closed) {
            self::shut($this->client);
        }
    }

    private function closedByPeer(?int $status = null, string $reason = ''): array
    {
        $this->closed = true;
        $this->closeFrame = true;
        $this->closeCode = $status;
        $this->closeReason = $status === null ? null : $reason;
        $this->acknowledge($status);
        self::shut($this->client);
        return [self::KIND_CLOSE, $status === null ? '' : (string) $status];
    }

    private function acknowledge(?int $status): void
    {
        $res = $this->tap->resource();
        if (!is_resource($res)) {
            return;
        }
        $mask = random_bytes(4);
        $body = $status === null ? '' : pack('n', $status) ^ substr($mask, 0, 2);
        try {
            stream_set_blocking($res, false);
            @fwrite($res, chr(0x88) . chr(0x80 | strlen($body)) . $mask . $body);
        } catch (\Throwable) {
        }
    }

    private function pull(?float $timeout): ?array
    {
        $deadline = $timeout === null ? null : microtime(true) + max(0.0, $timeout);
        $read = false;
        while (true) {
            try {
                $message = $this->message();
            } catch (\Throwable) {
                return [self::OP_LOST, ''];
            }
            if ($message !== null) {
                return $message;
            }
            $left = $deadline === null ? null : $deadline - microtime(true);
            if ($read && $left !== null && $left <= 0) {
                return null;
            }
            if (!$this->readable($left)) {
                return null;
            }
            if (!$this->fill(self::FILL_BYTES)) {
                return [self::OP_LOST, ''];
            }
            $read = true;
        }
    }

    private function fill(int $room): bool
    {
        $res = $this->tap->resource();
        if (!is_resource($res)) {
            return false;
        }
        $got = 0;
        stream_set_blocking($res, false);
        try {
            while ($got < $room) {
                $chunk = @fread($res, min(65536, $room - $got));
                if ($chunk === false || $chunk === '') {
                    return $got > 0 || ($chunk === '' && !feof($res));
                }
                $this->buf .= $chunk;
                $got += strlen($chunk);
                $this->heardAt = self::clock();
            }
            return true;
        } finally {
            if (is_resource($res)) {
                stream_set_blocking($res, true);
            }
        }
    }

    private function head(int $at): ?array
    {
        $have = strlen($this->buf) - $at;
        if ($have < 2) {
            return null;
        }
        $second = ord($this->buf[$at + 1]);
        $len = $second & 0x7f;
        $off = 2;
        if ($len === 126) {
            if ($have < 4) {
                return null;
            }
            $len = unpack('n', $this->buf, $at + 2)[1];
            $off = 4;
        } elseif ($len === 127) {
            if ($have < 10) {
                return null;
            }
            $len = unpack('J', $this->buf, $at + 2)[1];
            $off = 10;
        }
        $masked = ($second & 0x80) !== 0;
        $off += $masked ? 4 : 0;
        if ($len < 0 || $len > self::$maxMessageBytes) {
            throw new \RuntimeException('frame too large');
        }
        if ($have < $off + $len) {
            return null;
        }
        return [ord($this->buf[$at]), $at + $off, $len, $masked];
    }

    private function message(): ?array
    {
        while (($head = $this->head($this->pos)) !== null) {
            [$first, $start, $len, $masked] = $head;
            $payload = $len === 0 ? '' : substr($this->buf, $start, $len);
            if ($masked && $len > 0) {
                $payload ^= substr(str_repeat(substr($this->buf, $start - 4, 4), intdiv($len, 4) + 1), 0, $len);
            }
            $this->pos = $start + $len;
            if ($this->pos === strlen($this->buf)) {
                $this->buf = '';
                $this->pos = 0;
                $this->scan = 0;
            } elseif ($this->pos >= 1024 * 1024) {
                $this->buf = substr($this->buf, $this->pos);
                $this->scan = max(0, $this->scan - $this->pos);
                $this->pos = 0;
            }
            $op = $first & 0x0f;
            if ($op >= 8) {
                return [$op, $payload];
            }
            if ($op !== 0) {
                $this->partOp = $op;
                $this->part = '';
            }
            if (strlen($this->part) + $len > self::$maxMessageBytes) {
                throw new \RuntimeException('message too large');
            }
            if (($first & 0x80) === 0) {
                $this->part .= $payload;
                continue;
            }
            $whole = $this->part === '' ? $payload : $this->part . $payload;
            $op = $this->partOp ?? 2;
            $this->partOp = null;
            $this->part = '';
            return [$op, $whole];
        }
        return null;
    }

    private function readable(?float $timeout): bool
    {
        $res = $this->tap->resource();
        if ($res === null || !is_resource($res)) {
            return true;
        }
        $meta = stream_get_meta_data($res);
        if (($meta['unread_bytes'] ?? 0) > 0) {
            return true;
        }
        $r = [$res];
        $w = null;
        $e = null;
        if (self::$select !== null) {
            $n = (self::$select)($res, $timeout);
        } elseif ($timeout === null) {
            $n = @stream_select($r, $w, $e, null);
        } else {
            $t = max(0.0, $timeout);
            $sec = (int) floor($t);
            $n = @stream_select($r, $w, $e, $sec, (int) round(($t - $sec) * 1_000_000));
        }
        if ($n === false) {
            $wait = min(self::SELECT_FAILED_WAIT_S, $timeout ?? self::SELECT_FAILED_WAIT_S);
            if ($wait > 0) {
                usleep((int) (1_000_000 * $wait));
            }
            return true;
        }
        return $n > 0;
    }

    private function push(callable $send): bool
    {
        if ($this->closed || !$this->client->isConnected() || !$this->client->isWritable()) {
            return false;
        }
        try {
            $send();
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function shut(Client $client): void
    {
        try {
            $client->disconnect();
        } catch (\Throwable) {
        }
    }
}
