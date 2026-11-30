<?php

declare(strict_types=1);

namespace VocalStack\WP\Vendor\VocalStack\Tests;

use PHPUnit\Framework\TestCase;
use VocalStack\WP\Vendor\VocalStack\RealtimeSession;
use VocalStack\WP\Vendor\VocalStack\Tests\Support\WsServer;
use VocalStack\WP\Vendor\VocalStack\VocalStackException;

final class ReconnectTest extends TestCase
{
    private const READY = ['type' => 'session.ready'];

    private static function done(): array
    {
        return ['type' => 'session.done', 'reason' => 'eof', 'stats' => ['audioS' => 1, 'processingS' => 0.5, 'realtimeFactor' => 2]];
    }

    private static function committed(string $text): array
    {
        return ['type' => 'transcript.committed', 'segment' => ['seq' => 0, 'start' => 0, 'end' => 1, 'text' => $text, 'speaker' => 0, 'words' => []]];
    }

    public function testARestartCloseReconnectsToTheSameUrlAndTheSessionGoesOn(): void
    {
        $server = new WsServer(['connections' => [
            ['frames' => [self::READY, ['$delayMs' => 300], ['$close' => RealtimeSession::RESTART_CLOSE]]],
            ['frames' => [self::READY, ['$waitEof' => true], self::committed('carried on'), self::done()]],
        ]]);
        $session = RealtimeSession::connect('s', $server->url());
        $session->sendAudio(str_repeat("\0", 3200));
        $this->assertSame([], $session->poll(2.5));
        $this->assertFalse($session->ended());
        $session->sendAudio(str_repeat("\0", 1600));
        $session->eof();
        $texts = [];
        foreach ($session as $ev) {
            $texts[] = $ev['segment']['text'];
        }
        $this->assertSame(['carried on'], $texts);
        $this->assertSame('eof', $session->doneReason);
        $byConn = [];
        foreach ($server->received() as $f) {
            if ($f['op'] === 2) {
                $byConn[$f['conn']] = ($byConn[$f['conn']] ?? 0) + $f['payload'];
            }
        }
        $this->assertSame([0 => 3200, 1 => 1600], $byConn, 'audio on the first socket, then on the second');
    }

    public function testRestartClosesPastTheTriesAreEngineLost(): void
    {
        $again = ['frames' => [self::READY, ['$close' => RealtimeSession::RESTART_CLOSE]]];
        $server = new WsServer(['connections' => [$again, $again, $again, $again]]);
        $session = RealtimeSession::connect('s', $server->url(), readyDeadline: 2.0);
        try {
            iterator_to_array($session->events());
            $this->fail('no exception');
        } catch (VocalStackException $e) {
            $this->assertSame('engine_lost', $e->errorCode);
            $this->assertStringContainsString('1012', $e->getMessage());
        }
        $this->assertTrue($session->ended());
    }

    public function testSocketsThatStayedUpStartTheTriesAnew(): void
    {
        $steady = new \ReflectionProperty(RealtimeSession::class, 'steadyS');
        $before = $steady->getValue();
        $steady->setValue(null, 0.2);
        try {
            $again = ['frames' => [self::READY, ['$delayMs' => 300], ['$close' => RealtimeSession::RESTART_CLOSE]]];
            $server = new WsServer(['connections' => [
                $again, $again, $again, $again, $again,
                ['frames' => [self::READY, ['$waitEof' => true], self::committed('still here'), self::done()]],
            ]]);
            $session = RealtimeSession::connect('s', $server->url(), readyDeadline: 2.0);
            $this->assertSame([], $session->poll(8.0));
            $this->assertFalse($session->ended(), 'five restart closes, each after a steady socket');
            $session->eof();
            $texts = [];
            foreach ($session as $ev) {
                $texts[] = $ev['segment']['text'];
            }
            $this->assertSame(['still here'], $texts);
            $this->assertSame('eof', $session->doneReason);
        } finally {
            $steady->setValue(null, $before);
        }
    }

    private static function lost(array $then, bool $detail = false): WsServer
    {
        $silent = ['cutUpgrade' => true];
        $again = ['rejectUpgrade' => ['status' => 503, 'body' => ['code' => 'engine_unavailable', 'message' => 'The connection to this session was lost and is being restored. Try again in a moment.', 'data' => ['retryable' => true]]]];
        $gone = ['rejectUpgrade' => ['status' => 410, 'body' => ['code' => 'session_expired', 'message' => 'session token connect-by deadline has passed', 'data' => ['retryable' => false]]]];
        $served = ['frames' => [self::READY, ['$waitEof' => true], self::committed('carried on'), self::done()]];
        $drop = ['frames' => [self::READY, ['$delayMs' => 200], ['$drop' => true]]];
        $connections = [$drop];
        foreach ($then as $how) {
            $connections[] = ['again' => $again, 'gone' => $gone, 'served' => $served, 'drop' => $drop, 'silent' => $silent][$how];
        }
        return new WsServer(['detail' => $detail, 'connections' => $connections]);
    }

    private static function upgrades(WsServer $server): int
    {
        return count(array_filter($server->received(), fn (array $f): bool => $f['op'] === 0));
    }

    private static function quickWaits(int $ladder = 4): \Closure
    {
        $silent = new \ReflectionProperty(RealtimeSession::class, 'lostUnansweredWaitsS');
        $silentBefore = $silent->getValue();
        $silent->setValue(null, [0.05, 0.05, 0.05]);
        $waits = new \ReflectionProperty(RealtimeSession::class, 'lostWaitsS');
        $before = $waits->getValue();
        $waits->setValue(null, array_fill(0, $ladder, 0.05));
        $steady = new \ReflectionProperty(RealtimeSession::class, 'steadyS');
        $steadyBefore = $steady->getValue();
        $steady->setValue(null, 0.1);
        return function () use ($waits, $before, $steady, $steadyBefore, $silent, $silentBefore): void {
            $silent->setValue(null, $silentBefore);
            $waits->setValue(null, $before);
            $steady->setValue(null, $steadyBefore);
        };
    }

    private static function quickWaitsOnly(): \Closure
    {
        $waits = new \ReflectionProperty(RealtimeSession::class, 'lostWaitsS');
        $before = $waits->getValue();
        $waits->setValue(null, [0.05, 0.05, 0.05, 0.05]);
        return function () use ($waits, $before): void {
            $waits->setValue(null, $before);
        };
    }

    public function testASocketLostWithNoCloseFrameSoonAfterItOpenedIsOpenedAgainOnce(): void
    {
        $restore = self::quickWaitsOnly();
        try {
            $server = self::lost(['served']);
            $session = RealtimeSession::connect('s', $server->url(), readyDeadline: 2.0);
            $this->assertSame([], $session->poll(1.5));
            $this->assertFalse($session->ended(), 'the server died in the session\'s first seconds; it went on');
            $session->eof();
            $texts = [];
            foreach ($session as $ev) {
                $texts[] = $ev['segment']['text'];
            }
            $this->assertSame(['carried on'], $texts);
            $this->assertSame('eof', $session->doneReason);
        } finally {
            $restore();
        }
    }

    public function testASecondYoungSocketLostIsEngineLostSoADroppingServerCannotLoopTheClient(): void
    {
        $restore = self::quickWaitsOnly();
        try {
            $server = self::lost(['drop', 'served']);
            $session = RealtimeSession::connect('s', $server->url(), readyDeadline: 2.0);
            try {
                iterator_to_array($session->events());
                $this->fail('no exception');
            } catch (VocalStackException $e) {
                $this->assertSame('engine_lost', $e->errorCode);
            }
            $this->assertTrue($session->ended());
        } finally {
            $restore();
        }
    }

    public function testASocketLostWithNoCloseFrameIsOpenedAgainWhileTheServerSaysTryAgain(): void
    {
        $restore = self::quickWaits();
        try {
            $server = self::lost(['again', 'again', 'served']);
            $session = RealtimeSession::connect('s', $server->url(), readyDeadline: 2.0);
            $this->assertSame([], $session->poll(1.5));
            $this->assertFalse($session->ended(), 'the server its socket was on died; the session went on');
            $session->eof();
            $texts = [];
            foreach ($session as $ev) {
                $texts[] = $ev['segment']['text'];
            }
            $this->assertSame(['carried on'], $texts);
            $this->assertSame('eof', $session->doneReason);
        } finally {
            $restore();
        }
    }

    public function testASocketLostWithNoCloseFrameIsOpenedAgainAfterTriesThatGotNoAnswer(): void
    {
        $restore = self::quickWaits();
        try {
            $server = self::lost(['silent', 'silent', 'silent', 'served'], true);
            $session = RealtimeSession::connect('s', $server->url(), readyDeadline: 2.0);
            $this->assertSame([], $session->poll(1.5));
            $this->assertFalse($session->ended(), 'three tries with no answer, then let in');
            $session->eof();
            $texts = [];
            foreach ($session as $ev) {
                $texts[] = $ev['segment']['text'];
            }
            $this->assertSame(['carried on'], $texts);
            $this->assertSame('eof', $session->doneReason);
            $this->assertSame(5, self::upgrades($server));
        } finally {
            $restore();
        }
    }

    public function testTriesWithNoAnswerAreBoundedAndARefusalForGoodStillEndsAtOnce(): void
    {
        $restore = self::quickWaits(8);
        try {
            foreach ([
                [array_fill(0, 8, 'silent'), 5],
                [['again', 'silent', 'again', 'silent', 'silent', 'silent', 'silent', 'silent'], 7],
                [['silent', 'gone'], 3],
                [['gone'], 2],
            ] as [$then, $upgrades]) {
                $server = self::lost($then, true);
                $session = RealtimeSession::connect('s', $server->url(), readyDeadline: 2.0);
                try {
                    iterator_to_array($session->events());
                    $this->fail('no exception');
                } catch (VocalStackException $e) {
                    $this->assertSame('engine_lost', $e->errorCode, implode(',', $then));
                }
                $this->assertSame($upgrades, self::upgrades($server), implode(',', $then));
            }
        } finally {
            $restore();
        }
    }

    public function testAReconnectOfALiveSessionSaysTheLastCommittedLineItReceived(): void
    {
        $line = fn (int $seq): array => ['type' => 'transcript.committed', 'segment' => ['seq' => $seq, 'start' => $seq, 'end' => $seq + 1, 'text' => "line {$seq}", 'speaker' => 0, 'words' => []]];
        $restore = self::quickWaitsOnly();
        try {
            $server = new WsServer(['detail' => true, 'connections' => [
                ['frames' => [self::READY, ['$delayMs' => 200], ['$drop' => true]]],
                ['frames' => [self::READY, $line(0), $line(2), $line(1), ['$delayMs' => 200], ['$close' => RealtimeSession::RESTART_CLOSE]]],
                ['frames' => [self::READY, ['$waitEof' => true], $line(3), self::done()]],
            ]]);
            $session = RealtimeSession::connect('s', $server->url('/x'), readyDeadline: 2.0, resendBufferBytes: 0);
            $this->assertCount(3, $session->poll(3.0));
            $session->eof();
            foreach ($session as $ev) {
            }
            $this->assertSame('eof', $session->doneReason);
            $paths = array_values(array_map(fn (array $f): string => $f['payload'], array_filter($server->received(), fn (array $f): bool => $f['op'] === 0)));
            $this->assertSame(['/x', '/x', '/x?last_seq=2'], $paths, 'none before any line, after a lost socket or a restart close the highest seq received');
        } finally {
            $restore();
        }
    }

    public function testTriesWithNoAnswerEndWithin13SecondsOfTheLossWhateverTheSpread(): void
    {
        $get = fn (string $name) => (new \ReflectionProperty(RealtimeSession::class, $name))->getValue();
        $this->assertSame([2.0, 3.0, 4.0], $get('lostUnansweredWaitsS'));
        $this->assertSame([1.0, 2.0, 4.0, 8.0, 15.0, 15.0, 15.0, 15.0], $get('lostWaitsS'));
        $this->assertLessThanOrEqual(13.0, ($get('lostWaitsS')[0] + array_sum($get('lostUnansweredWaitsS'))) * (1 + $get('jitter')));
    }

    public function testACloseFrameWithNoStatusCodeIsEngineLostAtOnceNotASocketLost(): void
    {
        $restore = self::quickWaitsOnly();
        try {
            $server = new WsServer(['detail' => true, 'connections' => [
                ['frames' => [self::READY, self::committed('before the close'), ['$close' => true]]],
                ['frames' => [self::READY, self::committed('before the close'), ['$close' => true]]],
            ]]);
            $session = RealtimeSession::connect('s', $server->url(), readyDeadline: 2.0);
            $texts = [];
            try {
                foreach ($session as $ev) {
                    $texts[] = $ev['segment']['text'];
                }
                $this->fail('no exception');
            } catch (VocalStackException $e) {
                $this->assertSame('engine_lost', $e->errorCode);
                $this->assertStringContainsString('1005', $e->getMessage());
            }
            $this->assertSame(['before the close'], $texts, 'the line once: no second connection');
        } finally {
            $restore();
        }
    }

    public function testASocketLostWithNoCloseFrameIsEngineLostWhenItCannotGoOn(): void
    {
        $restore = self::quickWaits();
        try {
            foreach ([['gone', 'served'], ['again', 'again', 'again', 'again', 'served']] as $then) {
                $server = self::lost($then);
                $session = RealtimeSession::connect('s', $server->url(), readyDeadline: 2.0);
                try {
                    iterator_to_array($session->events());
                    $this->fail('no exception');
                } catch (VocalStackException $e) {
                    $this->assertSame('engine_lost', $e->errorCode, implode(',', $then));
                }
                $this->assertTrue($session->ended());
            }
        } finally {
            $restore();
        }
    }

    public function testAnyOtherCloseIsEngineLostAtOnce(): void
    {
        $server = new WsServer(['connections' => [
            ['frames' => [self::READY, ['$close' => 1011]]],
            ['frames' => [self::READY, self::done()]],
        ]]);
        $session = RealtimeSession::connect('s', $server->url());
        $t0 = microtime(true);
        try {
            iterator_to_array($session->events());
            $this->fail('no exception');
        } catch (VocalStackException $e) {
            $this->assertSame('engine_lost', $e->errorCode);
            $this->assertStringContainsString('1011', $e->getMessage());
        }
        $this->assertLessThan(0.9, microtime(true) - $t0, 'no reconnect wait');
    }
}
