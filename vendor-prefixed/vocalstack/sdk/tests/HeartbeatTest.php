<?php

declare(strict_types=1);

namespace VocalStack\WP\Vendor\VocalStack\Tests;

use PHPUnit\Framework\TestCase;
use VocalStack\WP\Vendor\VocalStack\RealtimeSession;
use VocalStack\WP\Vendor\VocalStack\Upload;
use VocalStack\WP\Vendor\VocalStack\Tests\Support\WsServer;
use VocalStack\WP\Vendor\VocalStack\VocalStackException;

final class HeartbeatTest extends TestCase
{
    private const BEAT_S = 0.2;
    private const BEAT_MS = 200;
    private const DEAD_S = self::BEAT_S * RealtimeSession::HEARTBEATS_MISSED;

    private static function ready(array $more = []): array
    {
        return ['type' => 'session.ready', 'heartbeatS' => self::BEAT_S] + $more;
    }

    private static function done(): array
    {
        return ['type' => 'session.done', 'reason' => 'eof', 'stats' => ['audioS' => 1, 'processingS' => 0.5, 'realtimeFactor' => 2]];
    }

    private static function committed(): array
    {
        return ['type' => 'transcript.committed', 'segment' => ['seq' => 0, 'start' => 0, 'end' => 1, 'text' => 'heard', 'speaker' => 0, 'words' => []]];
    }

    private static function speak(RealtimeSession $session, float $seconds, int &$n, int $each = 640): string
    {
        $sent = '';
        $until = microtime(true) + $seconds;
        while (microtime(true) < $until) {
            $chunk = '';
            for ($i = 0; $i < $each; $i += 4) {
                $chunk .= pack('N', $n++);
            }
            $sent .= $chunk;
            $session->sendAudio($chunk);
            usleep(20_000);
        }
        return $sent;
    }

    private static function heard(WsServer $server): array
    {
        $audio = [];
        $paths = [];
        foreach ($server->received() as $f) {
            if ($f['op'] === 0) {
                $paths[$f['conn']] = $f['payload'];
            } elseif ($f['op'] === 2 && !$f['late']) {
                $audio[$f['conn']] = ($audio[$f['conn']] ?? '') . base64_decode($f['data']);
            }
        }
        return [$paths, $audio];
    }

    private static function finish(RealtimeSession $session): array
    {
        $session->eof();
        $types = [];
        foreach ($session as $ev) {
            $types[] = $ev['type'];
        }
        return $types;
    }

    public function testEveryConnectAsksForHeartbeatsUnlessToldNotTo(): void
    {
        foreach ([[[], '/x?resend=30000&heartbeat=1'], [['heartbeat' => false], '/x?resend=30000']] as [$connect, $want]) {
            $server = new WsServer(['detail' => true, 'fullPath' => true, 'frames' => [self::ready()]]);
            $session = RealtimeSession::connect('s', $server->url('/x'), ...$connect);
            $session->close();
            $this->assertSame($want, self::heard($server)[0][0]);
        }
    }

    public function testADeadConnectionIsNoticedWithinThreeHeartbeatsAndTheKeptAudioIsSentAgainFromTheByteNamed(): void
    {
        $taken = 6400;
        $server = new WsServer(['detail' => true, 'fullPath' => true, 'lingerS' => 0.2, 'connections' => [
            ['beatMs' => self::BEAT_MS, 'frames' => [self::ready(), ['$waitBytes' => $taken], ['$freeze' => true]]],
            ['beatMs' => self::BEAT_MS, 'frames' => [self::ready(['resumeFrom' => $taken]), ['$waitEof' => true], self::committed(), self::done()]],
        ]]);
        $lost = [];
        $session = RealtimeSession::connect('s', $server->url('/x'), onAudioLost: function (int $n) use (&$lost): void {
            $lost[] = $n;
        });
        $n = 0;
        $started = microtime(true);
        $sent = self::speak($session, 3.5, $n);
        $this->assertSame(['transcript.committed'], self::finish($session));
        [$paths, $audio] = self::heard($server);
        $this->assertCount(2, $paths, 'one reconnect');
        $this->assertSame('/x?resend=30000&heartbeat=1&kept_from=0', $paths[1], 'the reconnect offers every byte of the dead socket it still keeps and names none itself');
        $this->assertGreaterThan(16 * 640, strlen($sent) - $taken, 'the dead socket had swallowed audio');
        $this->assertTrue(substr($audio[0], 0, $taken) . $audio[1] === $sent, 'the server heard every byte once, in order: ' . (strlen($audio[1]) + $taken) . ' of ' . strlen($sent));
        $this->assertSame([], $lost);
        $this->assertSame('eof', $session->doneReason);
        $this->assertLessThan(3.5 + 2.0, microtime(true) - $started);
    }

    public function testADeadConnectionIsBackWithinTheBound(): void
    {
        $server = new WsServer(['detail' => true, 'lingerS' => 0.2, 'connections' => [
            ['beatMs' => self::BEAT_MS, 'frames' => [self::ready(), ['$waitBytes' => 640], ['$freeze' => true]]],
            ['beatMs' => self::BEAT_MS, 'frames' => [self::ready(), ['$waitEof' => true], self::committed(), self::done()]],
        ]]);
        $session = RealtimeSession::connect('s', $server->url('/x'));
        $n = 0;
        self::speak($session, 3.0, $n);
        self::finish($session);
        $at = [];
        $first = null;
        foreach ($server->received() as $f) {
            if ($f['op'] === 0) {
                $at[$f['conn']] = $f['t'];
            }
        }
        $this->assertCount(2, $at);
        $back = $at[1] - $at[0];
        $this->assertGreaterThan(self::DEAD_S - self::BEAT_S, $back, 'not before three heartbeats were missed');
        $this->assertLessThan(self::DEAD_S + 0.3 + 1.3 + 0.5, $back, 'three heartbeats, then the first wait of a lost socket');
    }

    public function testAReconnectWhoseReadyNamesNoByteSendsNothingAgain(): void
    {
        $server = new WsServer(['detail' => true, 'lingerS' => 0.2, 'connections' => [
            ['beatMs' => self::BEAT_MS, 'frames' => [self::ready(), ['$waitBytes' => 6400], ['$freeze' => true]]],
            ['beatMs' => self::BEAT_MS, 'frames' => [self::ready(), ['$waitEof' => true], self::committed(), self::done()]],
        ]]);
        $session = RealtimeSession::connect('s', $server->url('/x'));
        $n = 0;
        $sent = self::speak($session, 3.5, $n);
        self::finish($session);
        [, $audio] = self::heard($server);
        $at = unpack('N', substr($audio[1], 0, 4))[1] * 4;
        $this->assertGreaterThan(6400, $at, 'what the dead socket was handed is not sent again');
        $this->assertTrue($audio[1] === substr($sent, $at), 'and what was sent while reconnecting follows whole');
    }

    public function testASocketLostWithNoCloseFrameAndNoHeartbeatPromisedOffersTheAudioKeptAndSendsItAgainFromTheByteNamed(): void
    {
        $stored = 3200;
        $server = new WsServer(['detail' => true, 'fullPath' => true, 'lingerS' => 0.2, 'connections' => [
            ['frames' => [['type' => 'session.ready'], ['$waitBytes' => 6400], ['$drop' => true]]],
            ['frames' => [['type' => 'session.ready', 'resumeFrom' => $stored], ['$waitEof' => true], self::committed(), self::done()]],
        ]]);
        $lost = [];
        $session = RealtimeSession::connect('s', $server->url('/x'), onAudioLost: function (int $n) use (&$lost): void {
            $lost[] = $n;
        });
        $n = 0;
        $sent = self::speak($session, 3.5, $n);
        $this->assertSame(['transcript.committed'], self::finish($session));
        [$paths, $audio] = self::heard($server);
        $this->assertCount(2, $paths, 'one reconnect');
        $this->assertSame('/x?resend=30000&heartbeat=1&kept_from=0', $paths[1], 'the reconnect offers every byte of the lost socket it still keeps and names none itself');
        $this->assertSame($stored, unpack('N', substr($audio[1], 0, 4))[1] * 4, 'the new socket starts at the byte the server named');
        $this->assertTrue(substr($audio[0], 0, $stored) . $audio[1] === $sent, 'the place the server stored and what was sent again make every byte once, in order');
        $this->assertSame([], $lost);
        $this->assertSame('eof', $session->doneReason);
    }

    public function testASocketLostWithNoCloseFrameWhoseNextReadyNamesNoByteGoesOnFromTheAudioSentAfterTheLoss(): void
    {
        $server = new WsServer(['detail' => true, 'fullPath' => true, 'lingerS' => 0.2, 'connections' => [
            ['frames' => [['type' => 'session.ready'], ['$waitBytes' => 6400], ['$drop' => true]]],
            ['frames' => [['type' => 'session.ready'], ['$waitEof' => true], self::committed(), self::done()]],
        ]]);
        $session = RealtimeSession::connect('s', $server->url('/x'));
        $n = 0;
        $sent = self::speak($session, 3.5, $n);
        self::finish($session);
        [$paths, $audio] = self::heard($server);
        $this->assertSame('/x?resend=30000&heartbeat=1&kept_from=0', $paths[1]);
        $at = unpack('N', substr($audio[1], 0, 4))[1] * 4;
        $this->assertGreaterThanOrEqual(6400, $at, 'nothing the lost socket was handed is sent again');
        $this->assertTrue($audio[1] === substr($sent, $at), 'and what was sent while reconnecting follows whole');
    }

    public function testASpeakerWhoSaysNothingIsNotCut(): void
    {
        $server = new WsServer(['detail' => true, 'connections' => [
            ['beatMs' => self::BEAT_MS, 'frames' => [self::ready(), ['$waitEof' => true], self::committed(), self::done()]],
        ]]);
        $session = RealtimeSession::connect('s', $server->url('/x'));
        $session->sendAudio(str_repeat("\0", 640));
        $this->assertSame([], $session->poll(self::DEAD_S * 16), 'sixteen times the dead time with heartbeats alone');
        $this->assertFalse($session->ended());
        $this->assertSame(['transcript.committed'], self::finish($session));
        $this->assertCount(1, self::heard($server)[0], 'no reconnect');
    }

    public function testASlowEngineIsNotCut(): void
    {
        $server = new WsServer(['detail' => true, 'connections' => [
            ['beatMs' => self::BEAT_MS, 'frames' => [self::ready(), ['$waitEof' => true], ['$delayMs' => (int) (self::DEAD_S * 4000)], self::committed(), self::done()]],
        ]]);
        $session = RealtimeSession::connect('s', $server->url('/x'));
        $n = 0;
        $sent = self::speak($session, self::DEAD_S * 8, $n);
        $this->assertSame(['transcript.committed'], self::finish($session));
        [$paths, $audio] = self::heard($server);
        $this->assertCount(1, $paths, 'no line for eight times the dead time, the last one long after eof: no reconnect');
        $this->assertTrue($audio[0] === $sent);
    }

    public function testAFileSentFasterThanTheServerReadsItIsNotCut(): void
    {
        $server = new WsServer(['connections' => [
            ['beatMs' => self::BEAT_MS, 'frames' => [self::ready(), ['$idleMs' => (int) (self::DEAD_S * 4000)], ['$waitEof' => true], self::committed(), self::done()]],
        ]]);
        $session = RealtimeSession::connect('s', $server->url('/x'), inputKind: 'file', refile: true);
        $data = str_repeat("\7", 8 * 1024 * 1024);
        $session->sendFile(Upload::bytes($data));
        $types = [];
        foreach ($session as $ev) {
            $types[] = $ev['type'];
        }
        $this->assertSame(['transcript.committed'], $types);
        $bytes = [];
        foreach ($server->received() as $f) {
            if ($f['op'] === 2) {
                $bytes[$f['conn']] = ($bytes[$f['conn']] ?? 0) + $f['payload'];
            }
        }
        $this->assertSame([0 => strlen($data)], $bytes, 'one upload on one socket');
    }

    public function testAServerThatPromisesNoHeartbeatIsNeverJudgedByItsSilenceNorIsOneWhoseClientTurnedThemOff(): void
    {
        foreach ([[['type' => 'session.ready'], []], [self::ready(), ['heartbeat' => false]]] as [$ready, $connect]) {
            $server = new WsServer(['detail' => true, 'connections' => [
                ['frames' => [$ready, ['$waitEof' => true], self::committed(), self::done()]],
            ]]);
            $session = RealtimeSession::connect('s', $server->url('/x'), ...$connect);
            $n = 0;
            self::speak($session, self::DEAD_S * 4, $n);
            $this->assertFalse($session->ended());
            $this->assertSame(['transcript.committed'], self::finish($session));
            $this->assertCount(1, self::heard($server)[0], 'no reconnect');
        }
    }

    public function testACallerThatWasAwayLongerThanTheDeadTimeReadsWhatCameMeanwhileBeforeItJudges(): void
    {
        $server = new WsServer(['detail' => true, 'connections' => [
            ['beatMs' => self::BEAT_MS, 'frames' => [self::ready(), ['$waitEof' => true], self::committed(), self::done()]],
        ]]);
        $session = RealtimeSession::connect('s', $server->url('/x'));
        for ($i = 0; $i < 3; $i++) {
            usleep((int) (self::DEAD_S * 2.5 * 1_000_000));
            $session->sendAudio(str_repeat("\0", 640));
            $this->assertSame([], $session->poll(0.0));
            $this->assertFalse($session->ended());
        }
        $this->assertSame(['transcript.committed'], self::finish($session));
        $this->assertCount(1, self::heard($server)[0], 'no reconnect');
    }

    public function testASecondDeadConnectionSoonAfterTheFirstIsEngineLost(): void
    {
        $dead = ['beatMs' => self::BEAT_MS, 'frames' => [self::ready(), ['$waitBytes' => 640], ['$freeze' => true]]];
        $server = new WsServer(['detail' => true, 'lingerS' => 0.2, 'connections' => [$dead, $dead, ['frames' => [self::ready(), self::done()]]]]);
        $session = RealtimeSession::connect('s', $server->url('/x'));
        $n = 0;
        try {
            self::speak($session, 4.0, $n);
            iterator_to_array($session->events());
            $this->fail('no exception');
        } catch (VocalStackException $e) {
            $this->assertSame('engine_lost', $e->errorCode);
        }
        $this->assertTrue($session->ended());
    }
}
