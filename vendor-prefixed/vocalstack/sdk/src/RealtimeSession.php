<?php

declare(strict_types=1);

namespace VocalStack\WP\Vendor\VocalStack;

use VocalStack\WP\Vendor\VocalStack\Http\ConnectionException;
use VocalStack\WP\Vendor\VocalStack\Http\WebSocket;
use VocalStack\WP\Vendor\VocalStack\Http\WebSocketRefused;
use VocalStack\WP\Vendor\VocalStack\Http\WebSocketTimeout;

final class RealtimeSession implements \IteratorAggregate
{
    public const DEFAULT_READY_DEADLINE_S = 30.0;

    public const KEEPALIVE_S = 20.0;

    public const SERVER_FRAME_TYPES = [
        'session.loading', 'session.queued', 'session.ready', 'transcript.committed', 'transcript.draft', 'transcript.words',
        'transcript.amended', 'transcript.latency', 'transcript.speaker', 'transcript.speakerGender',
        'transcript.speakerIdentified', 'transcript.speakerNumbers', 'transcript.sentence', 'transcript.translated', 'transcript.voice',
        'transcript.voiceStatus', 'transcript.progress', 'stream.pull', 'source.progress', 'source.prepared',
        'session.done', 'session.heartbeat', 'error',
    ];

    private const TIMEOUT = 0;
    private const SKIP = 1;
    private const END = 2;

    public ?string $doneReason = null;

    public ?array $stats = null;

    public const RESTART_CLOSE = 1012;
    public const RESEND_BUFFER_S = 30.0;
    public const RESUME_PARAM = 'resume_from';
    public const LAST_SEQ_PARAM = 'last_seq';
    public const RESEND_PARAM = 'resend';
    public const REFILE_PARAM = 'refile';
    public const HEARTBEAT_PARAM = 'heartbeat';
    public const KEPT_FROM_PARAM = 'kept_from';
    public const HEARTBEATS_MISSED = 3;
    private const FIRST_RETRY_AFTER_MOST_S = 30.0;
    private const RESTART_TRIES = 3;
    private const MAX_PENDING_BYTES = 4 * 1024 * 1024;
    private const EARLY_RECOVERIES = 1;
    private const KEPT_FRAMES = 32;
    private const LIVE_FRAMES = 256;
    private const FILE_FRAMES = 1024;
    private const INBOX_BYTES = 8 * 1024 * 1024;
    private const BROKEN_WAIT_S = 1.0;

    private ?VocalStackException $error = null;
    private bool $closed = false;
    private bool $pinged = false;
    private int $reconnects = 0;
    private float $openedAt;
    private int $earlyRecoveries = 0;
    private ?int $lastSeq = null;
    private static float $steadyS = 30.0;
    private static array $lostWaitsS = [1.0, 2.0, 4.0, 8.0, 15.0, 15.0, 15.0, 15.0];
    private static array $lostUnansweredWaitsS = [2.0, 3.0, 4.0];
    private static float $refusedTotalS = 90.0;
    private static float $lostTotalS = 90.0;
    private static float $lastTryS = 5.0;
    private static float $jitter = 0.3;
    private static ?\WeakMap $answered = null;
    private static ?\WeakMap $unanswered = null;
    private static ?\WeakMap $restarted = null;
    private array $texts = [];
    private int $textsDone = 0;
    private array $ring = [];
    private bool $opus = false;
    public const OPUS_PACKET_BYTES = 1280;
    public const AUDIO_PARAM = 'audio';
    private int $ringHead = 0;
    private int $ringTail = 0;
    private int $ringStart = 0;
    private int $sent = 0;
    private int $started = 0;
    private int $handed = 0;
    private int $base = 0;
    private ?int $from = null;
    private ?int $resume = null;
    private bool $broken = false;
    private float $failedAt = 0.0;
    private ?array $retry = null;
    private ?array $file = null;
    private array $inbox = [];
    private int $inboxBytes = 0;
    private int $frameBytes = 0;
    private int $framesGone = -1;
    private int $ringBytes;
    private bool $noticing = false;
    private bool $handing = false;
    private array $queued = [];
    private int $reruns = 0;
    private float $deadAfter = 0.0;
    private float $watchedFrom = 0.0;
    private float $steppedAt = 0.0;
    private ?int $kept = null;

    private ?\Closure $onFrame;
    private ?\Closure $onAudioLost;

    private function __construct(
        public readonly string $sessionId,
        private WebSocket $ws,
        ?callable $onFrame = null,
        private readonly ?string $streamUrl = null,
        private readonly float $readyDeadline = self::DEFAULT_READY_DEADLINE_S,
        int $ringBytes = 0,
        private readonly int $bytesPerSecond = 64000,
        ?callable $onAudioLost = null,
        private readonly bool $fileInput = false,
        private readonly bool $refile = false,
        private readonly bool $heartbeat = true,
        ?array $ready = null,
    ) {
        $this->onFrame = $onFrame === null ? null : \Closure::fromCallable($onFrame);
        $this->onAudioLost = $onAudioLost === null ? null : \Closure::fromCallable($onAudioLost);
        $this->ringBytes = $ringBytes;
        $this->openedAt = microtime(true);
        $this->watch($ready);
    }

    public static function heartbeatS(?array $ready): ?float
    {
        $s = $ready['heartbeatS'] ?? null;
        return (is_int($s) || is_float($s)) && is_finite((float) $s) && $s > 0 ? (float) $s : null;
    }

    public static function resumeFromOf(?array $ready): ?int
    {
        $n = $ready['resumeFrom'] ?? null;
        return is_int($n) && $n >= 0 ? $n : null;
    }

    private function watch(?array $ready): void
    {
        $every = $this->heartbeat ? self::heartbeatS($ready) : null;
        $this->deadAfter = $every === null ? 0.0 : $every * self::HEARTBEATS_MISSED;
        $this->watchedFrom = WebSocket::clock();
        $this->steppedAt = $this->watchedFrom;
    }

    private function quiet(): ?float
    {
        if ($this->deadAfter <= 0 || $this->broken || $this->retry !== null) {
            return null;
        }
        return WebSocket::clock() - max($this->watchedFrom, $this->ws->heardAt());
    }

    private function stepped(): void
    {
        $now = WebSocket::clock();
        if ($this->deadAfter > 0 && $now - $this->steppedAt > min(2.0, $this->deadAfter / (2 * self::HEARTBEATS_MISSED))) {
            $this->watchedFrom = $now;
        }
        $this->steppedAt = $now;
    }

    public static function connect(
        string $sessionId,
        string $streamUrl,
        float $readyDeadline = self::DEFAULT_READY_DEADLINE_S,
        ?callable $onFrame = null,
        float $resendBufferS = self::RESEND_BUFFER_S,
        ?int $resendBufferBytes = null,
        ?callable $onAudioLost = null,
        int $bytesPerSecond = 64000,
        ?string $inputKind = null,
        bool $refile = false,
        bool $heartbeat = true,
        bool $opus = false,
    ): self {
        $opus = $opus && !in_array($inputKind, ['file', 'url'], true);
        if ($opus) {
            $streamUrl = self::withText($streamUrl, self::AUDIO_PARAM, 'opus');
        }
        $ringBytes = $resendBufferBytes !== null ? (int) self::size('resendBufferBytes', $resendBufferBytes) : self::resendBytes(null, $resendBufferS);
        $hand = $onFrame === null ? null : \Closure::fromCallable($onFrame);
        $bytesPerSecond = max(1, $bytesPerSecond);
        $refile = $refile && in_array($inputKind, ['file', 'url'], true);
        $plain = self::withResend($streamUrl, $ringBytes * 1000 / $bytesPerSecond);
        $plain = $refile ? self::withQuery($plain, self::REFILE_PARAM, 1) : $plain;
        $plain = $heartbeat ? self::withQuery($plain, self::HEARTBEAT_PARAM, 1) : $plain;
        $url = $plain;
        $ready = null;
        for ($tries = 0; ; $tries++) {
            try {
                $ws = self::openReady($url, $readyDeadline, function (array $f) use ($hand, &$ready): void {
                    if ($f['type'] === 'session.ready') {
                        $ready = $f;
                    }
                    if ($hand !== null) {
                        try {
                            $hand($f);
                        } catch (\Throwable) {
                        }
                    }
                });
                break;
            } catch (VocalStackException $e) {
                $asked = isset(self::$answered[$e]) ? (float) self::$answered[$e] : 0.0;
                if ((!isset(self::$restarted[$e]) && $asked <= 0) || $tries >= self::RESTART_TRIES) {
                    throw $e;
                }
                $wait = $asked > 0
                    ? min($asked, self::FIRST_RETRY_AFTER_MOST_S) * (1 + self::$jitter * (mt_rand() / mt_getrandmax()))
                    : self::jittered((float) (2 ** $tries));
                usleep((int) (1_000_000 * $wait));
                $url = $ringBytes > 0 && isset(self::$restarted[$e]) && self::$restarted[$e] === 0 ? self::withResume($plain, 0) : $plain;
            }
        }
        $session = new self($sessionId, $ws, $onFrame, $streamUrl, $readyDeadline, $ringBytes, $bytesPerSecond, $onAudioLost, in_array($inputKind, ['file', 'url'], true), $refile, $heartbeat, $ready);
        $session->opus = $opus;
        return $session;
    }

    public function encoding(): string
    {
        return $this->opus ? 'opus' : 'pcm_f32le';
    }

    private function sizeOf(string $chunk): int
    {
        return $this->opus ? self::OPUS_PACKET_BYTES : strlen($chunk);
    }

    private static function withText(string $url, string $name, string $value): string
    {
        $hash = strpos($url, '#');
        $head = $hash === false ? $url : substr($url, 0, $hash);
        $tail = $hash === false ? '' : substr($url, $hash);
        return $head . (str_contains($head, '?') ? '&' : '?') . $name . '=' . $value . $tail;
    }

    public static function takenFrom(?string $reason): ?int
    {
        foreach (explode(';', (string) $reason) as $part) {
            if (preg_match('/^\s*taken\s*=\s*([0-9]{1,15})\s*$/i', $part, $m)) {
                return (int) $m[1];
            }
        }
        return null;
    }

    public static function withResume(string $url, int $from): string
    {
        return self::withQuery($url, self::RESUME_PARAM, $from);
    }

    public static function withResend(string $url, float $ms): string
    {
        return $ms >= 1 ? self::withQuery($url, self::RESEND_PARAM, (int) floor($ms)) : $url;
    }

    public static function bytesPerSecond(?array $options): int
    {
        $rate = (int) ($options['audio']['sampleRate'] ?? 16000) ?: 16000;
        $channels = (int) ($options['audio']['channels'] ?? 1) ?: 1;
        return $rate * $channels * 4;
    }

    private static function withQuery(string $url, string $name, int $value): string
    {
        $hash = strpos($url, '#');
        $head = $hash === false ? $url : substr($url, 0, $hash);
        $tail = $hash === false ? '' : substr($url, $hash);
        return $head . (str_contains($head, '?') ? '&' : '?') . $name . '=' . $value . $tail;
    }

    public static function resendBytes(?array $options, float $resendBufferS = self::RESEND_BUFFER_S): int
    {
        $seconds = self::size('resendBufferS', $resendBufferS);
        if (in_array($options['input']['kind'] ?? null, ['file', 'url'], true)) {
            return 0;
        }
        return (int) min((float) (1 << 40), ceil(self::bytesPerSecond($options) * $seconds));
    }

    private static function size(string $name, int|float $value): int|float
    {
        if (!is_finite((float) $value) || $value < 0) {
            throw new \InvalidArgumentException("{$name} must be a finite number, 0 or more");
        }
        return $value;
    }

    private static function jittered(float $seconds): float
    {
        return $seconds * (1 - self::$jitter + 2 * self::$jitter * (mt_rand() / mt_getrandmax()));
    }

    private static function openReady(string $streamUrl, float $readyDeadline, \Closure $hand, bool $inAll = false): WebSocket
    {
        $hard = microtime(true) + $readyDeadline;
        try {
            $ws = WebSocket::connect($streamUrl, [], $readyDeadline);
        } catch (WebSocketRefused $e) {
            $refused = self::upgradeRefused($e->status, $e->body);
            self::$answered ??= new \WeakMap();
            self::$answered[$refused] = $e->status === 503 && is_numeric($e->retryAfter) && is_finite((float) $e->retryAfter) ? max(0.0, (float) $e->retryAfter) : 0.0;
            throw $refused;
        } catch (WebSocketTimeout $e) {
            throw new VocalStackException(
                'capacity_exceeded',
                "the upgrade was not answered within {$readyDeadline}s",
                retryable: true,
                previous: $e,
            );
        } catch (ConnectionException $e) {
            $lost = new VocalStackException('engine_unavailable', 'connect failed: ' . $e->getMessage(), retryable: true, previous: $e);
            self::$unanswered ??= new \WeakMap();
            self::$unanswered[$lost] = true;
            throw $lost;
        }

        $sawFrame = false;
        $deadline = $inAll ? $hard : microtime(true) + $readyDeadline;
        while (true) {
            $frame = $ws->receive(max(0.0, $deadline - microtime(true)));
            if ($frame === null) {
                $ws->close();
                if ($sawFrame) {
                    throw new VocalStackException(
                        'engine_unavailable',
                        "engine did not become ready within {$readyDeadline}s",
                        retryable: true,
                    );
                }
                throw VocalStackException::capacityExceeded(
                    "no response from stream host within {$readyDeadline}s (fleet may be saturated)"
                );
            }
            [$kind, $payload] = $frame;
            if ($kind === WebSocket::KIND_CLOSE) {
                $closed = new VocalStackException('engine_unavailable', 'connection closed before ready', retryable: true);
                if ($payload === (string) self::RESTART_CLOSE) {
                    self::$restarted ??= new \WeakMap();
                    self::$restarted[$closed] = self::takenFrom($ws->closeReason()) ?? -1;
                }
                throw $closed;
            }
            if ($kind === WebSocket::KIND_PING || $kind === WebSocket::KIND_PONG) {
                continue;
            }
            $deadline = $inAll ? $hard : microtime(true) + $readyDeadline;
            if ($kind !== WebSocket::KIND_TEXT) {
                continue;
            }
            $sawFrame = true;
            $parsed = self::parseServerFrame($payload);
            if ($parsed === null) {
                continue;
            }
            $hand($parsed);
            if ($parsed['type'] === 'session.ready') {
                return $ws;
            }
            if ($parsed['type'] === 'error') {
                $ws->close();
                throw new VocalStackException(
                    (string) ($parsed['code'] ?? 'internal'),
                    (string) ($parsed['message'] ?? ''),
                    retryable: (bool) ($parsed['retryable'] ?? false),
                );
            }
        }
    }

    public static function upgradeRefused(int $status, ?string $body): VocalStackException
    {
        $parsed = null;
        if ($body !== null && $body !== '') {
            try {
                $parsed = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $parsed = null;
            }
        }
        if ($status === 503) {
            if (is_array($parsed) && ($parsed['code'] ?? null) === 'unavailable') {
                return VocalStackException::fromEnvelope($parsed, $status);
            }
            return VocalStackException::capacityExceeded('stream host answered 503 (fleet saturated)');
        }
        $ours = is_array($parsed) && is_string($parsed['code'] ?? null);
        if (($status === 502 || $status === 504) && !$ours) {
            return VocalStackException::capacityExceeded("stream host answered {$status} (no engine answered in time)");
        }
        return VocalStackException::fromEnvelope($parsed, $status);
    }

    public static function parseServerFrame(string $text): ?array
    {
        try {
            $raw = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($raw) || !in_array($raw['type'] ?? null, self::SERVER_FRAME_TYPES, true)) {
            return null;
        }
        return $raw;
    }

    public function sendAudio(string $pcm): void
    {
        if ($this->opus && $pcm === '') {
            return;
        }
        if ($this->error !== null) {
            $this->lose($this->sizeOf($pcm));
            return;
        }
        if ($this->closed || $this->doneReason !== null) {
            return;
        }
        if ($this->noticing) {
            $this->queued[] = $pcm;
            return;
        }
        $this->notice();
        $this->put($pcm);
        while ($this->queued !== []) {
            $next = array_shift($this->queued);
            if (is_array($next)) {
                $this->send($next[0]);
            } else {
                $this->put($next);
            }
        }
    }

    private function put(string $pcm): void
    {
        if ($this->error !== null) {
            $this->lose($this->sizeOf($pcm));
            return;
        }
        if ($this->closed || $this->doneReason !== null) {
            return;
        }
        $len = $this->sizeOf($pcm);
        $waiting = $this->from !== null || $this->broken;
        if ($waiting && $this->sent - ($this->from ?? $this->handed) + $len > max($this->ringBytes, self::MAX_PENDING_BYTES)) {
            $this->lose($len);
            return;
        }
        if ($len > 0) {
            $this->ring[$this->ringTail++] = $pcm;
            $this->sent += $len;
        }
        if (!$waiting) {
            $this->started = $this->sent;
            if ($this->ws->sendBinary($pcm)) {
                $this->handed = $this->sent;
            } else {
                $this->breakSocket();
            }
        }
        $this->trim();
    }

    private function notice(): void
    {
        if ($this->handing) {
            return;
        }
        $this->noticing = true;
        try {
            $this->absorb(0.0, true);
            if ($this->inboxBytes >= self::INBOX_BYTES && $this->retry === null && $this->ws->closeWaiting(self::INBOX_BYTES)) {
                $this->absorb(0.0);
            }
        } catch (VocalStackException) {
        } finally {
            $this->noticing = false;
        }
    }

    private function send(string $text): void
    {
        if ($this->closed) {
            return;
        }
        if ($this->noticing) {
            $this->queued[] = [$text];
            return;
        }
        $at = $this->sent;
        $i = $this->textsDone;
        for ($n = count($this->texts); $i < $n && $this->texts[$i][0] <= $at; $i++) {
        }
        array_splice($this->texts, $i, 0, [[$at, $text]]);
        $this->drain();
        $this->trim();
    }

    private function lose(int $bytes): void
    {
        if ($this->onAudioLost === null || $bytes <= 0) {
            return;
        }
        try {
            ($this->onAudioLost)($bytes);
        } catch (\Throwable) {
        }
    }

    private function drain(): void
    {
        while ($this->from === null && !$this->broken && $this->textsDone < count($this->texts) && $this->texts[$this->textsDone][0] <= $this->sent) {
            if (!$this->ws->sendText($this->texts[$this->textsDone][1])) {
                $this->breakSocket();
                return;
            }
            $this->textsDone++;
        }
    }

    private function breakSocket(): void
    {
        if ($this->closed || $this->streamUrl === null) {
            return;
        }
        $this->broken = true;
        $this->failedAt = microtime(true);
    }

    private function trim(): void
    {
        $floor = $this->from ?? min($this->sent - $this->ringBytes, $this->handed);
        if ($this->streamUrl === null) {
            $floor = $this->sent - $this->ringBytes;
        }
        if ($this->kept !== null) {
            $floor = min($floor, $this->kept);
        }
        while ($this->ringHead < $this->ringTail) {
            $end = $this->ringStart + $this->sizeOf($this->ring[$this->ringHead]);
            if ($end > $floor) {
                break;
            }
            unset($this->ring[$this->ringHead++]);
            $this->ringStart = $end;
        }
        $drop = 0;
        $done = $this->textsDone;
        if ($this->file !== null && $this->file['stamp'] === null) {
            $drop = $done;
        } elseif ($this->file !== null) {
            while ($drop < $done && $this->texts[$drop][0] < $this->base) {
                $drop++;
            }
            while ($done - $drop > self::FILE_FRAMES) {
                $this->framesGone = max($this->framesGone, $this->texts[$drop++][0]);
            }
        } else {
            while ($done - $drop > self::KEPT_FRAMES && ($this->texts[$drop][0] < $this->ringStart || $done - $drop > self::LIVE_FRAMES)) {
                $drop++;
            }
        }
        if ($drop > 0) {
            array_splice($this->texts, 0, $drop);
            $this->textsDone -= $drop;
        }
    }

    private function hold(?int $taken, bool $silent = false): void
    {
        $valid = $taken !== null && $this->base + $taken <= $this->started;
        $whole = !$valid && $this->file !== null && $this->fileInput;
        $start = $valid ? $this->base + $taken : ($whole ? $this->file['origin'] : $this->handed);
        if (($valid || $whole) && $this->file !== null && $this->file['stamp'] !== null && $start <= $this->framesGone) {
            $this->fail(new VocalStackException(
                'engine_lost',
                'The server restarted while the file was being sent and asked for it again from a byte before control frames that are no longer kept (the newest ' . self::FILE_FRAMES . ' are); send the file again in a new realtime session.',
                retryable: true,
            ));
        }
        if ($valid || $whole) {
            while ($this->textsDone > 0 && $this->texts[$this->textsDone - 1][0] >= $start) {
                $this->textsDone--;
            }
        }
        $lost = 0;
        if ($this->file !== null) {
            $this->sent = $start;
            $this->ring = [];
            $this->ringHead = 0;
            $this->ringTail = 0;
            $this->ringStart = $start;
        } elseif ($start < $this->ringStart) {
            $lost = $this->ringStart - $start;
            $start = $this->ringStart;
        }
        if ($this->opus && $this->file === null) {
            $start = $this->ringStart + intdiv($start - $this->ringStart, self::OPUS_PACKET_BYTES) * self::OPUS_PACKET_BYTES;
            if ($valid) {
                $start = max($this->ringStart, $start - self::OPUS_PACKET_BYTES);
            }
        }
        $this->resume = $valid ? $start - $this->base : null;
        $this->from = $start;
        $this->broken = false;
        $this->kept = $silent && !$valid && $this->file === null && $this->ringBytes > 0 ? min($start, max($this->ringStart, $this->base)) : null;
        $this->trim();
        if ($lost > 0) {
            $this->lose($lost);
        }
    }

    private function flush(?array $ready = null): void
    {
        $from = $this->from ?? $this->handed;
        $kept = $this->kept;
        $again = $kept === null || $this->resume !== null ? null : self::resumeFromOf($ready);
        $this->kept = null;
        if ($kept !== null && $again !== null) {
            $at = max($this->base + $again, $kept);
            if ($at < $from) {
                while ($this->textsDone > 0 && $this->texts[$this->textsDone - 1][0] >= $at) {
                    $this->textsDone--;
                }
                $from = $at;
            }
        }
        $this->watch($ready);
        $this->openedAt = microtime(true);
        $this->from = $from;
        $this->base = $from;
        $this->handed = $from;
        $this->started = $from;
        $this->resume = null;
        $this->broken = false;
        $this->pinged = false;
        $off = $this->ringStart;
        for ($i = $this->ringHead; $i < $this->ringTail; $i++) {
            $chunk = $this->ring[$i];
            $begin = $off;
            $off += $this->sizeOf($chunk);
            if ($off <= $this->from) {
                continue;
            }
            if (!$this->frames($this->from)) {
                return;
            }
            $this->started = $off;
            if (!$this->ws->sendBinary($this->from > $begin && !$this->opus ? substr($chunk, $this->from - $begin) : $chunk)) {
                $this->breakSocket();
                return;
            }
            $this->from = $off;
            $this->handed = $off;
        }
        if (!$this->frames($this->from)) {
            return;
        }
        $this->from = null;
        $this->trim();
        if ($this->file !== null && !$this->file['pumping'] && $this->file['end'] !== null && $this->sent < $this->file['end']) {
            $this->pumpFile();
        }
    }

    private function frames(int $upTo): bool
    {
        while ($this->textsDone < count($this->texts) && $this->texts[$this->textsDone][0] <= $upTo) {
            if (!$this->ws->sendText($this->texts[$this->textsDone][1])) {
                $this->breakSocket();
                return false;
            }
            $this->textsDone++;
        }
        return true;
    }

    private function letGo(): void
    {
        $this->texts = [];
        $this->textsDone = 0;
        $this->ring = [];
        $this->ringHead = 0;
        $this->ringTail = 0;
        $this->ringStart = $this->sent;
        $this->handed = $this->sent;
        $this->from = null;
        $this->kept = null;
        $this->deadAfter = 0.0;
        $this->retry = null;
        $this->broken = false;
    }

    private function waiting(): int
    {
        return $this->file !== null ? 0 : max(0, $this->sent - ($this->from ?? $this->handed));
    }

    private function end(VocalStackException $e): void
    {
        $failed = $this->error === null && !$this->closed && $this->doneReason === null;
        $waiting = $this->waiting();
        if ($failed) {
            $this->error = $e;
        }
        $this->closed = true;
        $this->letGo();
        $this->ws->abort();
        if ($failed) {
            $this->lose($waiting);
        }
    }

    private function fail(VocalStackException $e): never
    {
        $this->end($e);
        throw $this->error ?? $e;
    }

    private function closedBy(string $code, ?string $reason, bool $silent = false): int
    {
        if ($this->streamUrl !== null && $code === (string) self::RESTART_CLOSE) {
            $this->hold(self::takenFrom($reason));
            if (microtime(true) - $this->openedAt >= self::$steadyS) {
                $this->reconnects = 0;
            }
            $this->retry = ['restart' => true, 'at' => null, 'again' => 0, 'until' => null, 'tries' => 0, 'last' => false, 'unanswered' => 0, 'wait' => null];
            return self::SKIP;
        }
        $young = microtime(true) - $this->openedAt < self::$steadyS;
        if ($this->streamUrl !== null && $code === '' && (!$young || $this->earlyRecoveries < self::EARLY_RECOVERIES)) {
            if ($young) {
                $this->earlyRecoveries++;
            }
            $this->hold(null, $silent || !$this->fileInput);
            $this->retry = ['restart' => false, 'at' => null, 'again' => 0, 'until' => microtime(true) + self::$lostTotalS, 'tries' => 0, 'last' => false, 'unanswered' => 0, 'wait' => null];
            return self::SKIP;
        }
        $this->fail(self::engineLost($code === '' ? null : (int) $code));
    }

    private function retryStep(float $timeout): int
    {
        $restart = $this->retry['restart'];
        $now = microtime(true);
        $until = $this->retry['until'];
        if ($this->retry['at'] === null) {
            if ($restart) {
                if ($this->reconnects >= self::RESTART_TRIES) {
                    $this->fail(self::engineLost(self::RESTART_CLOSE));
                }
                $this->retry['at'] = $now + self::jittered((float) (2 ** $this->reconnects));
                $this->reconnects++;
            } else {
                if ($this->retry['tries'] >= count(self::$lostWaitsS) || $now >= $until) {
                    $this->fail(self::engineLost());
                }
                $step = (float) self::$lostWaitsS[$this->retry['tries']++];
                $wait = $this->retry['wait'] ?? $step;
                $this->retry['wait'] = null;
                $this->retry['at'] = min($until, $now + self::jittered((float) $wait));
            }
        }
        $left = $this->retry['at'] - $now;
        if ($left > 0) {
            if ($timeout <= 0) {
                return self::TIMEOUT;
            }
            usleep((int) (1_000_000 * min($timeout, $left)));
            return $timeout < $left ? self::TIMEOUT : self::SKIP;
        }
        $url = self::withResend($this->streamUrl, $this->ringBytes * 1000 / $this->bytesPerSecond);
        $url = $this->refile ? self::withQuery($url, self::REFILE_PARAM, 1) : $url;
        $url = $this->heartbeat ? self::withQuery($url, self::HEARTBEAT_PARAM, 1) : $url;
        $url = $this->kept === null || $this->resume !== null ? $url : self::withQuery($url, self::KEPT_FROM_PARAM, $this->kept - $this->base);
        $url = $this->resume === null ? $url : self::withResume($url, $this->resume);
        $url = $this->lastSeq === null || $this->fileInput ? $url : self::withQuery($url, self::LAST_SEQ_PARAM, $this->lastSeq);
        $within = $until === null ? $this->readyDeadline : min($this->readyDeadline, max(self::$lastTryS, $until - microtime(true)));
        $ready = null;
        try {
            $ws = self::openReady($url, $within, function (array $f) use (&$ready): void {
                if ($f['type'] === 'session.ready') {
                    $ready = $f;
                }
                $this->hand($f);
            }, true);
        } catch (VocalStackException $e) {
            if ($this->closed) {
                return self::END;
            }
            $answered = isset(self::$answered[$e]);
            $now = microtime(true);
            if (!$restart) {
                $again = $answered || (isset(self::$unanswered[$e]) && $this->retry['unanswered'] < count(self::$lostUnansweredWaitsS));
                if ($e->retryable && $again) {
                    $this->retry['wait'] = $answered ? null : self::$lostUnansweredWaitsS[$this->retry['unanswered']++];
                    $this->retry['at'] = null;
                    return self::SKIP;
                }
                $this->fail(self::engineLost());
            }
            if (!$e->retryable) {
                $this->fail($e);
            }
            if ($this->retry['last'] || ($until !== null && $now >= $until)) {
                $this->fail(self::engineLost(self::RESTART_CLOSE));
            }
            if (!$answered) {
                $this->retry['at'] = null;
                return self::SKIP;
            }
            $asked = (float) self::$answered[$e];
            if ($asked <= 0 && $this->retry['again'] >= count(self::$lostWaitsS)) {
                $this->fail(self::engineLost(self::RESTART_CLOSE));
            }
            $until = $this->retry['until'] ??= $now + self::$refusedTotalS;
            $left = $until - $now;
            $wait = $asked > 0
                ? $asked * (1 + self::$jitter * (mt_rand() / mt_getrandmax()))
                : self::jittered((float) self::$lostWaitsS[$this->retry['again']++]);
            $this->retry['last'] = $wait >= $left;
            $this->retry['at'] = $now + min($left, $wait);
            return self::SKIP;
        }
        if ($this->closed) {
            $ws->close();
            return self::END;
        }
        if ($this->fileInput && $this->resume === null) {
            $this->inbox[] = [null, 0];
        }
        $this->ws = $ws;
        $this->retry = null;
        $this->flush($ready);
        return self::SKIP;
    }

    public function sendFile(mixed $source, int $chunkBytes = 256 * 1024): void
    {
        $upload = Upload::from($source);
        $stamp = $upload->stamp();
        if ($stamp === null && $this->ringBytes > 0) {
            $this->sendOnce($upload, $chunkBytes);
            return;
        }
        $this->file = ['upload' => $upload, 'chunk' => $chunkBytes, 'origin' => $this->sent, 'end' => null, 'eof' => false, 'pumping' => false, 'opened' => false, 'stamp' => $stamp];
        $this->ring = [];
        $this->ringHead = 0;
        $this->ringTail = 0;
        $this->ringStart = $this->sent;
        $this->pumpFile();
    }

    private function sendOnce(Upload $upload, int $chunkBytes): void
    {
        try {
            foreach ($upload->chunks($chunkBytes) as $chunk) {
                do {
                    $trouble = $this->from !== null || $this->broken;
                    if ($trouble || $this->inboxBytes < self::INBOX_BYTES) {
                        try {
                            $this->absorb($trouble ? 0.05 : 0.0);
                        } catch (VocalStackException) {
                            return;
                        }
                    }
                    if ($this->error !== null || $this->doneReason !== null || $this->closed) {
                        return;
                    }
                } while ($this->from !== null || $this->broken);
                $this->sendAudio($chunk);
            }
        } catch (\RuntimeException $e) {
            $this->close();
            throw $e;
        }
        $this->eof();
    }

    private function absorb(float $timeout, bool $capped = false): void
    {
        $deadline = microtime(true) + $timeout;
        while (!$capped || $this->inboxBytes < self::INBOX_BYTES || $this->retry !== null || $this->broken) {
            $step = $this->step(max(0.0, $deadline - microtime(true)));
            if (is_array($step)) {
                $this->inbox[] = [$step, $this->frameBytes];
                $this->inboxBytes += $this->frameBytes;
                continue;
            }
            if ($step !== self::SKIP) {
                return;
            }
        }
    }

    private function pumpFile(): void
    {
        $this->file['pumping'] = true;
        $pos = -1;
        $chunks = null;
        $rest = '';
        $first = !$this->file['opened'];
        try {
            while (true) {
                $trouble = $this->from !== null || $this->broken;
                if ($trouble || $this->inboxBytes < self::INBOX_BYTES) {
                    $this->absorb($trouble ? 0.05 : 0.0);
                }
                if ($this->error !== null || $this->doneReason !== null || $this->closed) {
                    return;
                }
                if ($this->from !== null || $this->broken) {
                    continue;
                }
                if ($this->sent !== $pos) {
                    $first = !$this->file['opened'];
                    $pos = $this->sent;
                    $rest = '';
                    if ($pos < $this->file['origin']) {
                        throw new \OutOfRangeException('before the start of the file');
                    }
                    $stamp = $this->file['opened'] ? $this->file['upload']->stamp() : $this->file['stamp'];
                    if ($this->file['opened'] && $this->file['stamp'] === null) {
                        throw new \RuntimeException('the source can be read only once');
                    }
                    if ($this->file['opened'] && $stamp === null) {
                        throw new \RuntimeException('it is no longer there');
                    }
                    if ($this->file['opened'] && $stamp !== $this->file['stamp']) {
                        $this->end(new VocalStackException(
                            'engine_lost',
                            'The server restarted while the file was being sent, and the file has changed since it was first read; send it again in a new realtime session.',
                            retryable: true,
                        ));
                        return;
                    }
                    $chunks = $this->file['upload']->chunksFrom($pos - $this->file['origin'], $this->file['chunk']);
                    $chunks->valid();
                    $this->file['opened'] = true;
                }
                if ($rest === '') {
                    if (!$chunks->valid()) {
                        $this->file['end'] = $pos;
                        if ($this->file['eof']) {
                            $this->drain();
                        } else {
                            $this->file['eof'] = true;
                            $this->eof();
                        }
                        return;
                    }
                    $rest = $chunks->current();
                    $chunks->next();
                }
                $this->drain();
                if ($this->broken) {
                    continue;
                }
                $size = strlen($rest);
                if ($this->textsDone < count($this->texts) && $this->texts[$this->textsDone][0] > $this->sent) {
                    $size = min($size, $this->texts[$this->textsDone][0] - $this->sent);
                }
                $chunk = $size === strlen($rest) ? $rest : substr($rest, 0, $size);
                $rest = $size === strlen($rest) ? '' : substr($rest, $size);
                $this->sent += $size;
                $this->ringStart = $this->sent;
                $this->started = $this->sent;
                if ($this->ws->sendBinary($chunk)) {
                    $this->handed = $this->sent;
                    $pos = $this->sent;
                } else {
                    $this->breakSocket();
                    $rest = $chunk . $rest;
                }
            }
        } catch (VocalStackException $e) {
            if ($this->error === null && !$this->closed) {
                $this->end($e);
            }
        } catch (\RuntimeException | \OutOfRangeException $e) {
            if ($first) {
                $this->close();
                throw $e;
            }
            $this->end(new VocalStackException(
                'engine_lost',
                'The server restarted while the file was being sent, and the file could not be read again (' . $e->getMessage() . '); send it again in a new realtime session, from a path or a seekable stream.',
                retryable: true,
                previous: $e,
            ));
        } finally {
            if ($this->file !== null) {
                $this->file['pumping'] = false;
            }
        }
    }

    public function eof(): void
    {
        $this->send('{"type":"eof"}');
    }

    public function update(
        ?string $latencyMode = null,
        ?string $spokenLanguage = null,
        ?string $speakerLabels = null,
        ?array $translate = null,
    ): void {
        $frame = ['type' => 'session.update'];
        if ($latencyMode !== null) {
            $frame['latencyMode'] = $latencyMode;
        }
        if ($spokenLanguage !== null) {
            $frame['spokenLanguage'] = $spokenLanguage;
        }
        if ($speakerLabels !== null) {
            $frame['speakerLabels'] = $speakerLabels;
        }
        if ($translate !== null) {
            $frame['translate'] = array_values($translate);
        }
        $this->send((string) json_encode($frame, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public function cancel(): void
    {
        $this->send('{"type":"cancel"}');
    }

    public function close(): void
    {
        $this->closed = true;
        $this->retry = null;
        $this->ws->close();
    }

    public function events(): \Generator
    {
        while (true) {
            $step = $this->next(self::KEEPALIVE_S);
            if ($step === self::END) {
                return;
            }
            if ($step === self::TIMEOUT) {
                if ($this->retry !== null || $this->broken) {
                    continue;
                }
                if ($this->pinged) {
                    $this->closed = true;
                    $this->ws->close(1011);
                    $this->error = self::engineLost();
                    throw $this->error;
                }
                $this->pinged = $this->ws->ping();
                continue;
            }
            if (is_array($step)) {
                yield $step;
            }
        }
    }

    public function getIterator(): \Generator
    {
        return $this->events();
    }

    public function poll(float $timeout = 0.0): array
    {
        $out = [];
        $deadline = microtime(true) + $timeout;
        while (true) {
            $step = $this->next(max(0.0, $deadline - microtime(true)));
            if ($step === self::END || $step === self::TIMEOUT) {
                return $out;
            }
            if (is_array($step)) {
                $out[] = $step;
            }
        }
    }

    public function ended(): bool
    {
        return $this->doneReason !== null || $this->error !== null || $this->closed;
    }

    public function __destruct()
    {
        if (!$this->closed) {
            $this->closed = true;
            $this->ws->close();
        }
    }

    private function next(float $timeout): int|array
    {
        if ($this->inbox === []) {
            try {
                $step = $this->step($timeout);
            } catch (VocalStackException $e) {
                if ($this->inbox === []) {
                    throw $e;
                }
                $step = self::SKIP;
            }
            if ($this->inbox === []) {
                return $step;
            }
            if (is_array($step)) {
                $this->inbox[] = [$step, $this->frameBytes];
                $this->inboxBytes += $this->frameBytes;
            }
        }
        [$frame, $bytes] = array_shift($this->inbox);
        $this->inboxBytes -= $bytes;
        if ($frame === null) {
            $this->reruns++;
            return self::SKIP;
        }
        return $frame;
    }

    private function step(float $timeout): int|array
    {
        if ($this->error !== null) {
            throw $this->error;
        }
        if ($this->doneReason !== null || $this->closed) {
            return self::END;
        }
        if ($this->retry !== null) {
            return $this->retryStep($timeout);
        }
        $cut = false;
        if ($this->broken) {
            $left = max(0.0, self::BROKEN_WAIT_S - (microtime(true) - $this->failedAt));
            $cut = $left < $timeout;
            $timeout = min($timeout, $left);
        }
        $this->stepped();
        $quiet = $this->quiet();
        if ($quiet !== null) {
            $left = max(0.0, $this->deadAfter - $quiet);
            $cut = $cut || $left < $timeout;
            $timeout = min($timeout, $left);
        }
        $frame = $this->ws->receive($timeout);
        $this->steppedAt = WebSocket::clock();
        if ($frame === null && $quiet !== null && $this->quiet() >= $this->deadAfter) {
            $frame = $this->ws->receive(0.0);
            if ($frame === null && $this->quiet() >= $this->deadAfter) {
                $this->ws->abort();
                $this->pinged = false;
                return $this->closedBy('', null, true);
            }
        }
        if ($frame === null) {
            if ($this->broken && microtime(true) - $this->failedAt >= self::BROKEN_WAIT_S) {
                $this->ws->abort();
                $this->pinged = false;
                return $this->closedBy('', null);
            }
            return $cut ? self::SKIP : self::TIMEOUT;
        }
        $this->pinged = false;
        [$kind, $payload] = $frame;
        if ($kind === WebSocket::KIND_CLOSE) {
            return $this->closedBy($payload === '' && $this->ws->closedByFrame() ? '1005' : $payload, $this->ws->closeReason());
        }
        if ($kind !== WebSocket::KIND_TEXT) {
            return self::SKIP;
        }
        $parsed = self::parseServerFrame($payload);
        if ($parsed === null) {
            return self::SKIP;
        }
        $this->frameBytes = strlen($payload);
        $this->hand($parsed);
        $seq = $parsed['type'] === 'transcript.committed' ? ($parsed['segment']['seq'] ?? null) : null;
        if (is_int($seq) && $seq >= 0) {
            $this->lastSeq = max($this->lastSeq ?? 0, $seq);
        }
        if ($this->closed) {
            return self::END;
        }
        $type = (string) $parsed['type'];
        if ($type === 'session.done') {
            $this->doneReason = (string) ($parsed['reason'] ?? '');
            $this->stats = is_array($parsed['stats'] ?? null) ? $parsed['stats'] : null;
            return self::END;
        }
        if ($type === 'error') {
            $waiting = $this->waiting();
            $this->error = new VocalStackException(
                (string) ($parsed['code'] ?? 'internal'),
                (string) ($parsed['message'] ?? ''),
                retryable: (bool) ($parsed['retryable'] ?? false),
            );
            $this->lose($waiting);
            throw $this->error;
        }
        if (str_starts_with($type, 'transcript.')) {
            return $parsed;
        }
        return self::SKIP;
    }

    private static function engineLost(?int $closeCode = null): VocalStackException
    {
        $how = $closeCode ? " (close {$closeCode})" : '';
        return new VocalStackException(
            'engine_lost',
            "The connection to the transcription engine closed before the realtime session finished{$how}; open a new realtime session to continue.",
            retryable: true,
        );
    }

    private function hand(array $frame): void
    {
        if ($this->onFrame === null) {
            return;
        }
        $before = $this->handing;
        $this->handing = true;
        try {
            ($this->onFrame)($frame);
        } catch (\Throwable) {
        } finally {
            $this->handing = $before;
        }
    }
}
