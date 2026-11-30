<?php

declare(strict_types=1);

namespace VocalStack\WP\Vendor\VocalStack\Tests;

use PHPUnit\Framework\TestCase;
use VocalStack\WP\Vendor\VocalStack\Http\WebSocket;
use VocalStack\WP\Vendor\VocalStack\Http\WebSocketTap;
use VocalStack\WP\Vendor\VocalStack\Tests\Support\WsServer;

final class WebSocketTest extends TestCase
{
    private const READY = ['type' => 'session.ready'];

    private array $restore = [];
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->restore as [$prop, $before]) {
            $prop->setValue(null, $before);
        }
        $this->restore = [];
        foreach ($this->files as $file) {
            @unlink($file);
        }
        $this->files = [];
    }

    private function set(string $name, mixed $value): void
    {
        $prop = new \ReflectionProperty(WebSocket::class, $name);
        $this->restore[] = [$prop, $prop->getValue()];
        $prop->setValue(null, $value);
    }

    private static function frame(int $op, string $payload, bool $fin = true, ?string $mask = null): array
    {
        $len = strlen($payload);
        $bit = $mask === null ? 0 : 0x80;
        if ($len < 126) {
            $head = chr($bit | $len);
        } elseif ($len < 65536) {
            $head = chr($bit | 126) . pack('n', $len);
        } else {
            $head = chr($bit | 127) . pack('J', $len);
        }
        if ($mask !== null) {
            $payload ^= substr(str_repeat($mask, intdiv($len, 4) + 1), 0, $len);
        }
        return ['$raw' => base64_encode(chr(($fin ? 0x80 : 0) | $op) . $head . ($mask ?? '') . $payload)];
    }

    private static function open(array $frames, array $more = []): array
    {
        $server = new WsServer(['frames' => [self::READY, ...$frames]] + $more);
        $ws = WebSocket::connect($server->url());
        self::assertSame(WebSocket::KIND_TEXT, $ws->receive(2.0)[0]);
        return [$ws, $server];
    }

    public function testAMessageSentInSeveralFramesComesWholeAndAPingBetweenThemComesFirst(): void
    {
        $long = str_repeat('0123456789', 7000);
        [$ws, $server] = self::open([
            self::frame(1, 'hel', false),
            self::frame(9, 'now'),
            self::frame(0, 'lo'),
            self::frame(2, substr($long, 0, 100), false),
            self::frame(0, substr($long, 100, 200), false),
            self::frame(0, substr($long, 300)),
            ['$delayMs' => 300],
        ]);
        $this->assertSame([WebSocket::KIND_PING, 'now'], $ws->receive(2.0));
        $this->assertSame([WebSocket::KIND_TEXT, 'hello'], $ws->receive(2.0));
        $this->assertSame([WebSocket::KIND_BINARY, $long], $ws->receive(2.0));
        $this->assertSame([WebSocket::KIND_CLOSE, ''], $ws->receive(2.0));
    }

    public function testMaskedFramesAreUnmasked(): void
    {
        $long = str_repeat('abcdefg', 100);
        [$ws, $server] = self::open([
            self::frame(1, 'masked', true, "\x01\x02\x03\x04"),
            self::frame(1, $long, true, "\xff\x00\x7f\x80"),
            self::frame(1, 'ma', false, "\x11\x22\x33\x44"),
            self::frame(0, 'sked', true, "\x55\x66\x77\x88"),
            self::frame(8, pack('n', 1012) . 'restart;taken=5', true, "\x0a\x0b\x0c\x0d"),
            ['$delayMs' => 300],
        ]);
        $this->assertSame([WebSocket::KIND_TEXT, 'masked'], $ws->receive(2.0));
        $this->assertSame([WebSocket::KIND_TEXT, $long], $ws->receive(2.0));
        $this->assertSame([WebSocket::KIND_TEXT, 'masked'], $ws->receive(2.0));
        $this->assertSame([WebSocket::KIND_CLOSE, '1012'], $ws->receive(2.0));
        $this->assertSame('restart;taken=5', $ws->closeReason());
    }

    public function testAMessageOverTheSizeLimitInOneFrameOrInSeveralIsALostConnection(): void
    {
        $this->set('maxMessageBytes', 1000);
        [$ws, $server] = self::open([self::frame(1, str_repeat('a', 600), false), self::frame(0, str_repeat('b', 400)), ['$delayMs' => 300]]);
        $this->assertSame([WebSocket::KIND_TEXT, str_repeat('a', 600) . str_repeat('b', 400)], $ws->receive(2.0), 'at the limit it is taken');

        [$ws, $server] = self::open([self::frame(1, str_repeat('a', 600), false), self::frame(0, str_repeat('b', 401)), ['$delayMs' => 2000]]);
        $t0 = microtime(true);
        $this->assertSame([WebSocket::KIND_CLOSE, ''], $ws->receive(5.0), 'two frames, each under the limit, 1001 bytes together');
        $this->assertLessThan(1.0, microtime(true) - $t0);
        $this->assertFalse($ws->isOpen());
        $this->assertNull($ws->closeCode());

        [$ws, $server] = self::open([self::frame(1, str_repeat('a', 1001)), ['$delayMs' => 2000]]);
        $this->assertSame([WebSocket::KIND_CLOSE, ''], $ws->receive(5.0), 'one frame over the limit');
        $this->assertFalse($ws->isOpen());
    }

    public function testAFailingReadinessCheckWaitsInShortSleepsAndStillGivesTheFrame(): void
    {
        $asked = 0;
        $this->set('select', function () use (&$asked): bool {
            $asked++;
            return false;
        });
        [$ws, $server] = self::open([['$delayMs' => 1000], ['type' => 'late'], ['$delayMs' => 300]]);
        $t0 = microtime(true);
        $this->assertNull($ws->receive(0.0));
        $this->assertLessThan(0.05, microtime(true) - $t0, 'no timeout, no sleep');
        $cpu = self::cpu();
        $before = $asked;
        $t0 = microtime(true);
        $this->assertNull($ws->receive(0.5));
        $this->assertEqualsWithDelta(0.5, microtime(true) - $t0, 0.1, 'the timeout is kept');
        $this->assertLessThan(80, $asked - $before, 'about one look every 10 ms, not a spin');
        $t0 = microtime(true);
        $this->assertSame([WebSocket::KIND_TEXT, '{"type":"late"}'], $ws->receive(null), 'a read with no timeout gets the frame when it comes');
        $this->assertLessThan(1.5, microtime(true) - $t0);
        $this->assertLessThan(0.2, self::cpu() - $cpu, 'about 1.2 s of waiting used little processor time');
    }

    private static function cpu(): float
    {
        $u = getrusage();
        return $u['ru_utime.tv_sec'] + $u['ru_stime.tv_sec'] + ($u['ru_utime.tv_usec'] + $u['ru_stime.tv_usec']) / 1e6;
    }

    public function testOverTlsFramesInPiecesLargeFramesAndTheCloseAreReadAsOverPlainTcp(): void
    {
        if (!extension_loaded('openssl')) {
            $this->markTestSkipped('needs the openssl extension');
        }
        $key = @openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = $key === false ? false : @openssl_csr_new(['commonName' => '127.0.0.1'], $key);
        $cert = $csr === false ? false : @openssl_csr_sign($csr, null, $key, 1);
        if ($cert === false || !openssl_x509_export($cert, $certPem) || !openssl_pkey_export($key, $keyPem)) {
            $this->markTestSkipped('could not make a certificate: ' . openssl_error_string());
        }
        $pem = tempnam(sys_get_temp_dir(), 'vspem');
        $this->files[] = $pem;
        file_put_contents($pem, $certPem . $keyPem);

        $said = ['type' => 'transcript.committed', 'text' => 'split in two'];
        $big = str_repeat('tls', 100_000);
        $server = new WsServer(['tls' => $pem, 'detail' => true, 'frames' => [
            self::READY,
            ['$split' => $said, 'head' => 2, 'ms' => 600],
            self::frame(1, 'on', false),
            self::frame(0, 'e'),
            self::frame(2, $big),
            ['$waitBytes' => 5],
            ['$close' => 1012, 'reason' => 'restart;taken=5'],
        ]]);
        $tap = new WebSocketTap();
        $client = new \WebSocket\Client("wss://127.0.0.1:{$server->port}/x");
        $client->setContext(new \Phrity\Net\Context(stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]])));
        $client->addMiddleware(new \WebSocket\Middleware\CloseHandler());
        $client->addMiddleware($tap);
        $client->connect();
        $ws = (new \ReflectionClass(WebSocket::class))->newInstanceWithoutConstructor();
        (new \ReflectionMethod(WebSocket::class, '__construct'))->invoke($ws, $client, $tap);

        $this->assertSame(WebSocket::KIND_TEXT, $ws->receive(2.0)[0]);
        usleep(200_000);
        $t0 = microtime(true);
        $this->assertNull($ws->receive(0.0), 'two bytes of a frame are in');
        $this->assertLessThan(0.05, microtime(true) - $t0);
        $this->assertSame([WebSocket::KIND_TEXT, json_encode($said)], $ws->receive(2.0));
        $this->assertSame([WebSocket::KIND_TEXT, 'one'], $ws->receive(2.0));
        $this->assertSame([WebSocket::KIND_BINARY, $big], $ws->receive(2.0));
        $this->assertTrue($ws->sendBinary('audio'));
        $this->assertSame([WebSocket::KIND_CLOSE, '1012'], $ws->receive(2.0));
        $this->assertSame('restart;taken=5', $ws->closeReason());
        $ops = array_column($server->received(), 'op');
        $this->assertSame([0, 2, 8], $ops, 'the server got the upgrade, the audio and the answer to its close');
    }
}
