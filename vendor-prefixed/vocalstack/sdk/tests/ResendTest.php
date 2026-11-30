<?php

declare(strict_types=1);

namespace VocalStack\WP\Vendor\VocalStack\Tests;

use PHPUnit\Framework\TestCase;
use VocalStack\WP\Vendor\VocalStack\Http\WebSocket;
use VocalStack\WP\Vendor\VocalStack\RealtimeSession;
use VocalStack\WP\Vendor\VocalStack\Tests\Support\WsServer;
use VocalStack\WP\Vendor\VocalStack\Upload;
use VocalStack\WP\Vendor\VocalStack\VocalStackException;

final class ResendTest extends TestCase
{
    private const READY = ['type' => 'session.ready'];
    private const AGAIN = ['code' => 'engine_unavailable', 'message' => 'The connection to this session was lost and is being restored. Try again in a moment.', 'data' => ['retryable' => true]];

    private array $restore = [];

    protected function tearDown(): void
    {
        foreach ($this->restore as [$prop, $before]) {
            $prop->setValue(null, $before);
        }
        $this->restore = [];
    }

    private function set(string $name, mixed $value): void
    {
        $prop = new \ReflectionProperty(RealtimeSession::class, $name);
        $this->restore[] = [$prop, $prop->getValue()];
        $prop->setValue(null, $value);
    }

    private static function served(): array
    {
        return ['frames' => [self::READY, ['$waitEof' => true], ['type' => 'session.done', 'reason' => 'eof', 'stats' => ['audioS' => 1, 'processingS' => 0.5, 'realtimeFactor' => 2]]]];
    }

    private static function restart(int $afterBytes, string $reason, int $delayMs = 0): array
    {
        $frames = [self::READY, ['$waitBytes' => $afterBytes]];
        if ($delayMs > 0) {
            $frames[] = ['$late' => true];
            $frames[] = ['$delayMs' => $delayMs];
        }
        $frames[] = ['$close' => RealtimeSession::RESTART_CLOSE, 'reason' => $reason];
        return ['frames' => $frames];
    }

    private static function again(?string $retryAfter = null): array
    {
        return ['rejectUpgrade' => ['status' => 503, 'body' => self::AGAIN, 'headers' => $retryAfter === null ? [] : ['Retry-After' => $retryAfter]]];
    }

    private static function audio(int $from, int $n): string
    {
        $out = '';
        for ($i = $from; $i < $from + $n; $i++) {
            $out .= chr(($i * 31 + ($i >> 8)) & 255);
        }
        return $out;
    }

    private static function whole(int $n): string
    {
        return str_repeat(self::audio(0, 65536), intdiv($n, 65536));
    }

    private static function feed(RealtimeSession $session, int $from, int $to, int $chunk): void
    {
        for ($off = $from; $off < $to; $off += $chunk) {
            $session->sendAudio(self::audio($off, $chunk));
        }
    }

    private static function through(RealtimeSession $session, float $seconds): array
    {
        $out = [];
        $until = microtime(true) + $seconds;
        while (($left = $until - microtime(true)) > 0 && !$session->ended()) {
            array_push($out, ...$session->poll(min(0.1, $left)));
        }
        return $out;
    }

    private static function finish(RealtimeSession $session): void
    {
        $session->eof();
        foreach ($session as $ev) {
        }
    }

    private static function took(WsServer $server, array $taken): array
    {
        $by = [];
        $texts = [];
        $paths = [];
        foreach ($server->received() as $f) {
            if ($f['op'] === 0) {
                $paths[$f['conn']] = $f['payload'];
                continue;
            }
            if ($f['late']) {
                continue;
            }
            if ($f['op'] === 2) {
                $by[$f['conn']] = ($by[$f['conn']] ?? '') . base64_decode($f['data']);
            } elseif ($f['op'] === 1) {
                $texts[$f['conn']][] = [json_decode($f['payload'], true)['type'], $f['at']];
            }
        }
        $heard = '';
        foreach ($by as $conn => $data) {
            $heard .= isset($taken[$conn]) ? substr($data, 0, $taken[$conn]) : $data;
        }
        return [$heard, $by, $texts, $paths];
    }

    public function testTheSocketGivesTheCloseReasonBesideTheCode(): void
    {
        $server = new WsServer(['frames' => [self::READY, ['$close' => 1012, 'reason' => 'restart;taken=7']]]);
        $ws = WebSocket::connect($server->url());
        $this->assertNull($ws->closeCode());
        $this->assertNull($ws->closeReason());
        $this->assertSame(WebSocket::KIND_TEXT, $ws->receive(2.0)[0]);
        $this->assertSame([WebSocket::KIND_CLOSE, '1012'], $ws->receive(2.0), 'the frame a caller gets is what it was');
        $this->assertSame(1012, $ws->closeCode());
        $this->assertSame('restart;taken=7', $ws->closeReason());

        $bare = new WsServer(['frames' => [self::READY, ['$close' => 1012]]]);
        $ws = WebSocket::connect($bare->url());
        $ws->receive(2.0);
        $this->assertSame([WebSocket::KIND_CLOSE, '1012'], $ws->receive(2.0));
        $this->assertSame('', $ws->closeReason());

        $dropped = new WsServer(['frames' => [self::READY, ['$drop' => true]]]);
        $ws = WebSocket::connect($dropped->url());
        $ws->receive(2.0);
        $this->assertSame([WebSocket::KIND_CLOSE, ''], $ws->receive(2.0));
        $this->assertNull($ws->closeCode());
        $this->assertNull($ws->closeReason());
    }

    public function testTheCloseReasonIsReadForTakenWhateverItsCaseAndSpacing(): void
    {
        $this->assertSame(5000, RealtimeSession::takenFrom('restart;taken=5000'));
        $this->assertSame(5000, RealtimeSession::takenFrom('restart; Taken = 5000 '));
        $this->assertSame(0, RealtimeSession::takenFrom('TAKEN=0'));
        $this->assertSame(12, RealtimeSession::takenFrom('taken=12;restart'));
        foreach (['restart', '', 'restart;taken=', 'restart;taken=abc', 'restart;taken=-5', 'restart;taken=1.5', 'restart;taken=0x10', 'restart;mistaken=5', 'restart;taken=1234567890123456', 'the relay is restarting; reconnect', null] as $bad) {
            $this->assertNull(RealtimeSession::takenFrom($bad), (string) $bad);
        }
    }

    public function testTheBufferIsSizedFromTheAudioFormatAndAFileKeepsNone(): void
    {
        $this->assertSame(30 * 16000 * 4, RealtimeSession::resendBytes(null));
        $this->assertSame(10 * 48000 * 2 * 4, RealtimeSession::resendBytes(['audio' => ['sampleRate' => 48000, 'channels' => 2]], 10.0));
        $this->assertSame(0, RealtimeSession::resendBytes(['input' => ['kind' => 'file']]), 'a file is read again, not kept');
        $this->assertSame(0, RealtimeSession::resendBytes(null, 0.0));
        $this->assertSame(1 << 40, RealtimeSession::resendBytes(null, 1e300), 'a size past what an integer holds is capped');
    }

    public function testASizeThatIsNotAFiniteNumberOf0OrMoreIsRefusedBeforeAnythingIsOpened(): void
    {
        foreach ([['resendBufferS' => NAN], ['resendBufferS' => INF], ['resendBufferS' => -1.0], ['resendBufferBytes' => -5]] as $bad) {
            try {
                RealtimeSession::connect('s', 'ws://127.0.0.1:1/x', ...$bad);
                $this->fail('accepted ' . json_encode(array_keys($bad)));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString(array_key_first($bad), $e->getMessage());
            }
        }
    }

    public function testTheStartOfAReconnectIsStatedAsOneMoreQueryParameter(): void
    {
        $this->assertSame('wss://h/v1/realtime/sessions/t/socket?resume_from=48000', RealtimeSession::withResume('wss://h/v1/realtime/sessions/t/socket', 48000));
        $this->assertSame('wss://h/s?a=1&resume_from=0', RealtimeSession::withResume('wss://h/s?a=1', 0));
        $this->assertSame('wss://h/s?resume_from=5#x', RealtimeSession::withResume('wss://h/s#x', 5));
        $this->assertSame('wss://h/s?resend=30000&resume_from=7', RealtimeSession::withResume(RealtimeSession::withResend('wss://h/s', 30000), 7));
        $this->assertSame('wss://h/s?a=1&resend=5000#x', RealtimeSession::withResend('wss://h/s?a=1#x', 5000.9));
        $this->assertSame('wss://h/s', RealtimeSession::withResend('wss://h/s', 0));
        $this->assertSame('wss://h/s', RealtimeSession::withResend('wss://h/s', 0.5));
    }

    public function testTheLengthOfTheBufferIsToldInMilliseconds(): void
    {
        foreach ([
            [[], '/x?resend=30000'],
            [['resendBufferS' => 5.0], '/x?resend=5000'],
            [['resendBufferBytes' => 640000], '/x?resend=10000'],
            [['resendBufferBytes' => 640000, 'bytesPerSecond' => 384000], '/x?resend=1666'],
            [['resendBufferS' => 0.0], '/x'],
        ] as [$params, $want]) {
            $server = new WsServer(['detail' => true, 'connections' => [['frames' => [self::READY]]]]);
            $session = RealtimeSession::connect('s', $server->url('/x'), ...$params);
            $session->close();
            [, , , $paths] = self::took($server, []);
            $this->assertSame($want, $paths[0], json_encode($params));
        }
    }

    public function testTakenResendsFromThatByteAndTheServerHearsEveryByteOnceInOrder(): void
    {
        $server = new WsServer(['detail' => true, 'connections' => [self::restart(6400, 'restart;taken=5001'), self::served()]]);
        $lost = [];
        $session = RealtimeSession::connect('s', $server->url('/x'), onAudioLost: function (int $bytes) use (&$lost): void {
            $lost[] = $bytes;
        });
        self::feed($session, 0, 6400, 800);
        usleep(200_000);
        self::feed($session, 6400, 9600, 800);
        $this->assertSame([], $session->poll(0.0));
        self::feed($session, 9600, 12000, 800);
        $session->update(translate: ['fr']);
        $this->assertSame([], self::through($session, 2.0));
        $this->assertFalse($session->ended());
        self::feed($session, 12000, 16000, 800);
        self::finish($session);
        $this->assertSame('eof', $session->doneReason);
        [$heard, $by, $texts, $paths] = self::took($server, [0 => 5001]);
        $this->assertSame(hash('sha256', self::audio(0, 16000)), hash('sha256', $heard), 'what the server took of the first socket and all of the second is the whole stream');
        $this->assertSame(10999, strlen($by[1]), 'the second socket starts at byte 5001: the exact byte, whatever the sample size');
        $this->assertSame([['session.update', 6999], ['eof', 10999]], $texts[1], 'a frame sent while reconnecting keeps its place in the audio');
        $this->assertSame([0 => '/x?resend=30000', 1 => '/x?resend=30000&resume_from=5001'], $paths, 'the reconnect says where its audio starts, counted on the socket that closed');
        $this->assertSame([], $lost);
    }

    public function testFramesWrittenToTheClosingSocketAfterByteNAreSentAgainAndAnEofThereStillEndsTheSession(): void
    {
        $server = new WsServer(['detail' => true, 'connections' => [self::restart(16000, 'restart;taken=16000', 300), self::served()]]);
        $session = RealtimeSession::connect('s', $server->url('/x'));
        for ($off = 0; $off < 32000; $off += 800) {
            $session->sendAudio(self::audio($off, 800));
            if ($off === 16800) {
                $session->update(spokenLanguage: 'fr');
            }
            usleep(5000);
        }
        $session->eof();
        $t0 = microtime(true);
        foreach ($session as $ev) {
        }
        $this->assertLessThan(8.0, microtime(true) - $t0);
        $this->assertSame('eof', $session->doneReason, 'the session ended');
        [$heard, , $texts] = self::took($server, [0 => 16000]);
        $this->assertSame(hash('sha256', self::audio(0, 32000)), hash('sha256', $heard));
        $this->assertSame([['session.update', 1600], ['eof', 16000]], $texts[1]);
    }

    public function testTakenOnALaterSocketCountsFromThatSocketsFirstByteAlsoWhenItComesRightAfterAResend(): void
    {
        $server = new WsServer(['detail' => true, 'connections' => [self::restart(6400, 'restart;taken=5001'), self::restart(2000, 'restart;taken=1003'), self::served()]]);
        $session = RealtimeSession::connect('s', $server->url('/x'));
        self::feed($session, 0, 16000, 800);
        $this->assertSame([], self::through($session, 5.0));
        $this->assertFalse($session->ended());
        self::feed($session, 16000, 16800, 800);
        self::finish($session);
        [$heard, $by, $texts, $paths] = self::took($server, [0 => 5001, 1 => 1003]);
        $this->assertSame(hash('sha256', self::audio(0, 16800)), hash('sha256', $heard));
        $this->assertSame(16800 - 6004, strlen($by[2]), 'the third socket starts at byte 5001 + 1003');
        $this->assertSame('/x?resend=30000&resume_from=1003', $paths[2]);
        $this->assertSame([['eof', 16800 - 6004]], $texts[2]);
    }

    public function testAFrameWrittenBetweenByteNAndTheOldestKeptAudioIsStillSentAgain(): void
    {
        $server = new WsServer(['detail' => true, 'connections' => [self::restart(8000, 'restart;taken=1000'), self::served()]]);
        $lost = [];
        $session = RealtimeSession::connect('s', $server->url('/x'), resendBufferBytes: 2000, onAudioLost: function (int $bytes) use (&$lost): void {
            $lost[] = $bytes;
        });
        for ($off = 0; $off < 8000; $off += 1000) {
            if ($off === 3000) {
                $session->update(spokenLanguage: 'fr');
            }
            $session->sendAudio(self::audio($off, 1000));
        }
        usleep(300_000);
        $session->poll(0.0);
        $this->assertSame([5000], $lost, 'said when the close was read, not when the next socket was up');
        self::through($session, 2.0);
        self::finish($session);
        [, , $texts, $paths] = self::took($server, []);
        $this->assertSame('/x?resend=31&resume_from=6000', $paths[1]);
        $this->assertSame([['session.update', 0], ['eof', 2000]], $texts[1]);
    }

    public function testCloseFromOnFrameWhileTheNextSocketOpensLeavesNoSocketOpen(): void
    {
        $server = new WsServer(['detail' => true, 'connections' => [self::restart(64, 'restart;taken=64'), ['frames' => [self::READY, ['$delayMs' => 3000]]]]]);
        $session = null;
        $readies = 0;
        $session = RealtimeSession::connect('s', $server->url(), onFrame: function (array $f) use (&$session, &$readies): void {
            if ($f['type'] === 'session.ready' && ++$readies === 2) {
                $session->close();
            }
        });
        $session->sendAudio(self::audio(0, 64));
        $t0 = microtime(true);
        $this->assertSame([], iterator_to_array($session->events()));
        $this->assertTrue($session->ended());
        $this->assertLessThan(2.5, microtime(true) - $t0);
        $closes = array_filter($server->received(), fn (array $f) => $f['op'] === 8 && $f['conn'] === 1);
        $this->assertCount(1, $closes, 'the socket that opened was closed, with nothing sent to it');
        $this->assertSame([], array_filter($server->received(), fn (array $f) => $f['op'] === 2 && $f['conn'] === 1));
    }

    public function testAFrameWrittenInTheMiddleOfAFileLandsAtItsExactByteWhenTheFileIsReadAgain(): void
    {
        $total = 300000;
        MidFile::$data = self::audio(0, $total);
        MidFile::$at = 65536;
        stream_wrapper_register('vsmid', MidFile::class);
        try {
            $server = new WsServer(['detail' => true, 'connections' => [self::restart(200000, 'restart;taken=1001', 50), self::served()]]);
            $session = RealtimeSession::connect('s', $server->url('/x'));
            MidFile::$hit = function () use ($session): void {
                $session->update(spokenLanguage: 'fr');
            };
            $session->sendFile(fopen('vsmid://file', 'rb'), 65536);
            foreach ($session as $ev) {
            }
            $this->assertSame('eof', $session->doneReason);
            [$heard, , $texts] = self::took($server, [0 => 1001]);
            $this->assertSame(hash('sha256', MidFile::$data), hash('sha256', $heard));
            $first = array_values(array_filter($texts[0] ?? [], fn (array $t) => $t[0] === 'session.update'));
            $this->assertCount(1, $first, 'the frame reached the first socket');
            $at = $first[0][1];
            $this->assertGreaterThan(1001, $at);
            $this->assertSame([['session.update', $at - 1001], ['eof', $total - 1001]], $texts[1]);
        } finally {
            stream_wrapper_unregister('vsmid');
        }
    }

    public function testAFileChangedOrGoneBeforeItIsReadAgainEndsTheSessionWithAClearErrorThroughEvents(): void
    {
        $total = 1024 * 1024;
        foreach ([['changed', 'has changed'], ['gone', 'could not be read again']] as [$what, $message]) {
            $path = tempnam(sys_get_temp_dir(), 'vsfile');
            file_put_contents($path, self::whole($total));
            try {
                $server = new WsServer(['connections' => [self::restart($total, 'restart;taken=1000', 300), self::served()]]);
                $session = RealtimeSession::connect('s', $server->url());
                $session->sendFile($path, 65536);
                if ($what === 'changed') {
                    file_put_contents($path, 'x', FILE_APPEND);
                } else {
                    unlink($path);
                }
                try {
                    foreach ($session as $ev) {
                    }
                    $this->fail('no exception');
                } catch (VocalStackException $e) {
                    $this->assertSame('engine_lost', $e->errorCode, $what);
                    $this->assertStringContainsString($message, $e->getMessage());
                }
                $this->assertTrue($session->ended());
            } finally {
                @unlink($path);
            }
        }
    }

    public function testSendFileThrowsOnlyForItsSourceOnTheFirstReadAndTheSessionIsThenClosed(): void
    {
        $server = new WsServer(['connections' => [self::served()]]);
        $session = RealtimeSession::connect('s', $server->url());
        try {
            $session->sendFile(sys_get_temp_dir() . '/vs-resend-no-such-file.bin');
            $this->fail('no exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('cannot open', $e->getMessage());
        }
        $this->assertTrue($session->ended());
        $this->assertSame([], iterator_to_array($session->events()));
    }

    public function testTakenOlderThanTheKeptAudioResendsWhatIsKeptAndSaysHowMuchWasLost(): void
    {
        $server = new WsServer(['detail' => true, 'connections' => [self::restart(5000, 'restart;taken=100'), self::served()]]);
        $lost = [];
        $session = RealtimeSession::connect('s', $server->url('/x'), resendBufferBytes: 1000, onAudioLost: function (int $bytes) use (&$lost): void {
            $lost[] = $bytes;
        });
        self::feed($session, 0, 5000, 500);
        $this->assertSame([], self::through($session, 2.0));
        self::feed($session, 5000, 5500, 500);
        self::finish($session);
        [, $by, , $paths] = self::took($server, []);
        $this->assertSame([3900], $lost, 'bytes 100 to 4000 were no longer kept');
        $this->assertSame(hash('sha256', self::audio(4000, 1500)), hash('sha256', $by[1]), 'the last 1000 bytes kept, then the new audio');
        $this->assertSame('/x?resend=15&resume_from=4000', $paths[1], 'the server is told the audio starts later than it asked');
    }

    public function testACloseFrameIsTheCloseAtOnceWhenTheServerNeverClosesTheConnection(): void
    {
        $server = new WsServer(['lingerS' => 20, 'frames' => [self::READY, ['$delayMs' => 200], ['$close' => 1012, 'reason' => 'restart;taken=7']], 'hold' => true]);
        $ws = WebSocket::connect($server->url());
        $ws->receive(2.0);
        $t0 = microtime(true);
        $this->assertSame([WebSocket::KIND_CLOSE, '1012'], $ws->receive(10.0));
        $this->assertLessThan(1.0, microtime(true) - $t0, 'the frame is the close; nothing waits for the connection to end');
        $this->assertSame('restart;taken=7', $ws->closeReason());
        $this->assertFalse($ws->isOpen());
        $this->assertFalse($ws->sendBinary('late'), 'the socket is given up');
        $t0 = microtime(true);
        $ws->close();
        $this->assertLessThan(0.1, microtime(true) - $t0);

        $held = ['frames' => [self::READY, ['$delayMs' => 200], ['$close' => 1012, 'reason' => 'restart;taken=0']], 'hold' => true];
        $server = new WsServer(['detail' => true, 'connections' => [$held, self::served()]]);
        $session = RealtimeSession::connect('s', $server->url('/x'));
        $t0 = microtime(true);
        self::finish($session);
        $this->assertLessThan(3.0, microtime(true) - $t0, 'the next socket is opened after the first wait of a restart, about a second');
        $this->assertSame('eof', $session->doneReason);
        [, , $texts, $paths] = self::took($server, []);
        $this->assertSame('/x?resend=30000&resume_from=0', $paths[1]);
        $this->assertSame([['eof', 0]], $texts[1]);
    }

    public function testAudioSentForLongerThanTheBufferBeforeTheNextPollIsKeptFromTheByteTheServerTook(): void
    {
        $held = self::restart(4000, 'restart;taken=3000') + ['hold' => true];
        $server = new WsServer(['detail' => true, 'connections' => [$held, self::served()]]);
        $lost = [];
        $session = RealtimeSession::connect('s', $server->url('/x'), resendBufferBytes: 2000, bytesPerSecond: 64, onAudioLost: function (int $bytes) use (&$lost): void {
            $lost[] = $bytes;
        });
        self::feed($session, 0, 4000, 500);
        usleep(300_000);
        self::feed($session, 4000, 8000, 500);
        $this->assertSame([], $lost, '62 seconds of audio were sent after the close with no poll, the buffer keeps 31');
        $this->assertSame([], self::through($session, 2.5));
        $this->assertFalse($session->ended());
        self::feed($session, 8000, 8500, 500);
        self::finish($session);
        [, $by, , $paths] = self::took($server, []);
        $this->assertSame([], $lost);
        $this->assertSame('/x?resend=31250&resume_from=3000', $paths[1]);
        $this->assertSame(hash('sha256', self::audio(3000, 5500)), hash('sha256', $by[1] ?? ''), 'the next socket gets every byte from the one the server took');
    }

    public function testACloseTheBufferCannotCoverIsSaidInBytesByTheFirstSendAfterIt(): void
    {
        $held = self::restart(5000, 'restart;taken=100') + ['hold' => true];
        $server = new WsServer(['detail' => true, 'connections' => [$held, self::served()]]);
        $lost = [];
        $session = RealtimeSession::connect('s', $server->url('/x'), resendBufferBytes: 1000, onAudioLost: function (int $bytes) use (&$lost): void {
            $lost[] = $bytes;
        });
        self::feed($session, 0, 5000, 500);
        usleep(300_000);
        $session->sendAudio(self::audio(5000, 500));
        $this->assertSame([3900], $lost, 'bytes 100 to 4000 were no longer kept; said by the send that found the close, with no poll');
        self::feed($session, 5500, 9000, 500);
        $this->assertSame([3900], $lost, 'nothing more is let go while the next socket is not up');
        $this->assertSame([], self::through($session, 2.5));
        self::finish($session);
        [, $by, , $paths] = self::took($server, []);
        $this->assertSame([3900], $lost);
        $this->assertSame('/x?resend=15&resume_from=4000', $paths[1]);
        $this->assertSame(hash('sha256', self::audio(4000, 5000)), hash('sha256', $by[1] ?? ''));
    }

    private function onlySendThroughARestart(RealtimeSession $session, array &$lost, WsServer $next, int $conn): void
    {
        $mb = 1024 * 1024;
        self::feed($session, 0, 4000, 500);
        usleep(300_000);
        $t0 = microtime(true);
        for ($i = 0; $i < 6; $i++) {
            $session->sendAudio(str_repeat(chr(65 + $i), $mb));
            usleep(500_000);
        }
        $this->assertSame([], $lost, 'six megabytes sent after the close with no poll: the sends opened the next socket, nothing waited past the four that may wait');
        self::finish($session);
        $this->assertSame('eof', $session->doneReason);
        $opened = null;
        foreach ($next->received() as $f) {
            if ($f['op'] === 0 && $f['conn'] === $conn) {
                $opened = $f['t'];
            }
        }
        [, $by, , $paths] = self::took($next, []);
        $this->assertNotNull($opened);
        $this->assertLessThan(2.0, $opened - $t0, 'the next socket is opened about a second after the send that read the close');
        $this->assertSame('/x?resend=30000&resume_from=3000', $paths[$conn]);
        $this->assertSame([], $lost);
        $this->assertSame(1000 + 6 * $mb, strlen($by[$conn] ?? ''));
        $this->assertSame(hash('sha256', self::audio(3000, 1000)), hash('sha256', substr($by[$conn], 0, 1000)));
        $this->assertSame('ABCDEF', implode('', array_map(fn (int $i): string => $by[$conn][1000 + $i * $mb], range(0, 5))));
    }

    public function testACallerThatOnlySendsIsOnItsNextSocketAboutASecondAfterARestartCloseAndLosesNothing(): void
    {
        $held = self::restart(4000, 'restart;taken=3000') + ['hold' => true];
        $server = new WsServer(['detail' => true, 'connections' => [$held, self::served()]]);
        $lost = [];
        $session = RealtimeSession::connect('s', $server->url('/x'), onAudioLost: function (int $bytes) use (&$lost): void {
            $lost[] = $bytes;
        });
        $this->onlySendThroughARestart($session, $lost, $server, 1);
    }

    public function testACallerThatOnlySendsOverTlsReadsTheRestartCloseInASendAndIsCarriedOnTheSameWay(): void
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
        file_put_contents($pem, $certPem . $keyPem);
        try {
            $first = new WsServer(['tls' => $pem, 'lingerS' => 20] + self::restart(4000, 'restart;taken=3000') + ['hold' => true]);
            $next = new WsServer(['detail' => true, 'connections' => [self::served()]]);
            $tap = new \VocalStack\WP\Vendor\VocalStack\Http\WebSocketTap();
            $client = new \WebSocket\Client("wss://127.0.0.1:{$first->port}/x");
            $client->setContext(new \Phrity\Net\Context(stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]])));
            $client->addMiddleware(new \WebSocket\Middleware\CloseHandler());
            $client->addMiddleware($tap);
            $client->connect();
            $ws = (new \ReflectionClass(WebSocket::class))->newInstanceWithoutConstructor();
            (new \ReflectionMethod(WebSocket::class, '__construct'))->invoke($ws, $client, $tap);
            $this->assertSame(WebSocket::KIND_TEXT, $ws->receive(2.0)[0]);
            $lost = [];
            $session = (new \ReflectionClass(RealtimeSession::class))->newInstanceWithoutConstructor();
            (new \ReflectionMethod(RealtimeSession::class, '__construct'))->invoke($session, 's', $ws, null, $next->url('/x'), 5.0, 1_920_000, 64000, function (int $bytes) use (&$lost): void {
                $lost[] = $bytes;
            });
            $this->onlySendThroughARestart($session, $lost, $next, 0);
        } finally {
            @unlink($pem);
        }
    }

    public function testACallerThatOnlySendsIsToldOfEveryByteOnceTheSessionCouldNotBeCarriedOn(): void
    {
        $gone = ['rejectUpgrade' => ['status' => 410, 'body' => ['code' => 'session_expired', 'message' => 'This realtime session can no longer be connected to.']]];
        $server = new WsServer(['detail' => true, 'connections' => [self::restart(4000, 'restart;taken=3000') + ['hold' => true], $gone]]);
        $lost = [];
        $session = RealtimeSession::connect('s', $server->url('/x'), onAudioLost: function (int $bytes) use (&$lost): void {
            $lost[] = $bytes;
        });
        self::feed($session, 0, 4000, 500);
        usleep(300_000);
        $sent = 4000;
        for ($i = 0; $i < 40 && !$session->ended(); $i++) {
            $session->sendAudio(self::audio($sent, 500));
            $sent += 500;
            usleep(100_000);
        }
        $this->assertTrue($session->ended(), 'the refused reconnect ended the session inside a send');
        $this->assertSame($sent - 3000, array_sum($lost), 'every byte after the one the server took: what waited for the next socket, and the send that met the end');
        $before = count($lost);
        self::feed($session, $sent, $sent + 1500, 500);
        $this->assertSame([500, 500, 500], array_slice($lost, $before), 'each send after the session ended is said with its size');
        try {
            $session->poll(0.0);
            $this->fail('the session\'s error is thrown by the next poll');
        } catch (VocalStackException $e) {
            $this->assertSame('session_expired', $e->errorCode);
        }
    }

    public function testAnErrorFrameReadWhileAudioWaitsBehindAWriteThatFailedSaysTheBytesThatWaited(): void
    {
        $server = new WsServer(['lingerS' => 5, 'frames' => [self::READY, ['$waitBytes' => 1000], ['$delayMs' => 300], ['type' => 'error', 'code' => 'invalid_audio', 'message' => 'not audio', 'retryable' => false], ['$delayMs' => 1500]]]);
        $lost = [];
        $session = RealtimeSession::connect('s', $server->url('/x'), onAudioLost: function (int $bytes) use (&$lost): void {
            $lost[] = $bytes;
        });
        self::feed($session, 0, 1000, 500);
        (new \ReflectionProperty(RealtimeSession::class, 'failedAt'))->setValue($session, microtime(true));
        (new \ReflectionProperty(RealtimeSession::class, 'broken'))->setValue($session, true);
        $session->sendAudio(self::audio(1000, 600));
        $this->assertSame([], $lost, 'kept for the next socket');
        usleep(500_000);
        try {
            $session->poll(0.0);
            $this->fail('the error frame ends the session');
        } catch (VocalStackException $e) {
            $this->assertSame('invalid_audio', $e->errorCode);
        }
        $this->assertSame([600], $lost, 'the bytes that waited are said when the error ends the session');
        $session->sendAudio(self::audio(1600, 500));
        $this->assertSame([600, 500], $lost);
    }

    public function testARestartCloseBeforeReadyIsFollowedLikeOneAfterItAndOnlySoManyTimes(): void
    {
        $this->set('jitter', 0.0);
        $comeAgain = ['frames' => [['$close' => 1012, 'reason' => 'restart;taken=0']]];
        $noByte = ['frames' => [['type' => 'session.loading', 'stage' => 'model'], ['$close' => 1012, 'reason' => 'restart']]];
        $server = new WsServer(['detail' => true, 'connections' => [$comeAgain, $noByte, self::served()]]);
        $lost = [];
        $t0 = microtime(true);
        $session = RealtimeSession::connect('s', $server->url('/x'), onAudioLost: function (int $bytes) use (&$lost): void {
            $lost[] = $bytes;
        });
        $this->assertEqualsWithDelta(3.0, microtime(true) - $t0, 0.8, 'the waits of a restart: 1 s, then 2 s');
        self::feed($session, 0, 2000, 500);
        self::finish($session);
        $this->assertSame('eof', $session->doneReason);
        [, $by, , $paths] = self::took($server, []);
        $this->assertSame(['/x?resend=30000', '/x?resend=30000&resume_from=0', '/x?resend=30000'], $paths);
        $this->assertSame(hash('sha256', self::audio(0, 2000)), hash('sha256', $by[2] ?? ''));
        $this->assertSame([], $lost);

        $server = new WsServer(['detail' => true, 'connections' => array_fill(0, 4, $comeAgain)]);
        try {
            RealtimeSession::connect('s', $server->url('/x'));
            $this->fail('the tries of a restart are three');
        } catch (VocalStackException $e) {
            $this->assertSame('engine_unavailable', $e->errorCode);
            $this->assertTrue($e->retryable);
            $this->assertSame('connection closed before ready', $e->getMessage(), 'the fourth close ends it; a fifth connect would have found no server');
        }
        $paths = array_values(array_filter($server->received(), fn (array $f): bool => $f['op'] === 0));
        $this->assertCount(4, $paths, 'the first connect and three more tries');
    }

    private static function committed(string $text, int $seq = 0): array
    {
        return ['type' => 'transcript.committed', 'segment' => ['seq' => $seq, 'start' => 0, 'end' => 1, 'text' => $text, 'speaker' => 0, 'words' => []]];
    }

    private static function seqs(array $events): array
    {
        return array_map(fn (array $e): int => $e['segment']['seq'], $events);
    }

    public function testAFrameThatArrivesInPiecesHoldsNoSendOrPollAndComesWholeOnceItsRestIsIn(): void
    {
        $said = self::committed('split in two');
        $server = new WsServer(['frames' => [self::READY, ['$split' => $said, 'head' => 2, 'ms' => 1200], ['$waitEof' => true], self::served()['frames'][2]]]);
        $session = RealtimeSession::connect('s', $server->url());
        usleep(300_000);
        $t0 = microtime(true);
        $session->sendAudio(self::audio(0, 800));
        $this->assertLessThan(0.2, microtime(true) - $t0, 'two bytes of a frame are in: a send does not wait for the rest');
        $t0 = microtime(true);
        $this->assertSame([], $session->poll(0.0));
        $this->assertLessThan(0.2, microtime(true) - $t0, 'nor does a poll with no timeout');
        $session->sendAudio(self::audio(800, 800));
        $this->assertSame([$said], self::through($session, 2.0), 'the frame is whole once its rest arrived');
        self::finish($session);
        $this->assertSame('eof', $session->doneReason);
    }

    public function testSendAudioFromAFrameCallbackInsideSendAudioKeepsTheOrderOfAudioAndOfFrames(): void
    {
        $server = new WsServer(['detail' => true, 'frames' => [
            self::READY, ['$waitBytes' => 800], self::committed('a', 0), self::committed('b', 1), self::committed('c', 2), ['$waitEof' => true], self::served()['frames'][2],
        ]]);
        $session = null;
        $seen = [];
        $next = 1600;
        $session = RealtimeSession::connect('s', $server->url(), onFrame: function (array $f) use (&$session, &$seen, &$next): void {
            if ($f['type'] === 'transcript.committed') {
                $seen[] = $f['segment']['seq'];
                $session->sendAudio(self::audio($next, 100));
                $next += 100;
            }
        });
        $session->sendAudio(self::audio(0, 800));
        usleep(300_000);
        $session->sendAudio(self::audio(800, 800));
        $this->assertSame([0, 1, 2], $seen, 'the frames were handed inside the send');
        $this->assertSame([0, 1, 2], self::seqs($session->poll(0.0)), 'and come from the next poll in the order they arrived');
        self::finish($session);
        [$heard] = self::took($server, []);
        $this->assertSame(hash('sha256', self::audio(0, 1900)), hash('sha256', $heard), 'audio sent from the callback follows the audio of the send it ran in');
    }

    public function testControlFramesFromAFrameCallbackInsideSendAudioFollowItsAudioInTheOrderTheyWereCalled(): void
    {
        $server = new WsServer(['detail' => true, 'frames' => [
            self::READY, ['$waitBytes' => 800], self::committed('a', 0), ['$waitEof' => true], self::served()['frames'][2],
        ]]);
        $session = null;
        $session = RealtimeSession::connect('s', $server->url(), onFrame: function (array $f) use (&$session): void {
            if ($f['type'] === 'transcript.committed') {
                $session->sendAudio(self::audio(1600, 100));
                $session->update(spokenLanguage: 'fr');
                $session->sendAudio(self::audio(1700, 100));
                $session->eof();
            }
        });
        $session->sendAudio(self::audio(0, 800));
        usleep(300_000);
        $session->sendAudio(self::audio(800, 800));
        foreach ($session as $ev) {
        }
        $this->assertSame('eof', $session->doneReason);
        [$heard, , $texts] = self::took($server, []);
        $this->assertSame(hash('sha256', self::audio(0, 1800)), hash('sha256', $heard));
        $this->assertSame([['session.update', 1700], ['eof', 1800]], $texts[0], 'after the audio of the send they were called in, each where it was called, eof last');
    }

    public function testFramesThatArriveJustBeforeARestartCloseAreAllDeliveredInOrder(): void
    {
        $held = ['frames' => [self::READY, ['$waitBytes' => 1600], self::committed('a', 0), self::committed('b', 1), self::committed('c', 2), ['$close' => 1012, 'reason' => 'restart;taken=1600']], 'hold' => true];

        $server = new WsServer(['detail' => true, 'connections' => [$held, self::served()]]);
        $session = RealtimeSession::connect('s', $server->url('/x'));
        self::feed($session, 0, 1600, 800);
        $got = [];
        foreach ($session->events() as $ev) {
            $got[] = $ev;
            if (count($got) === 3) {
                break;
            }
        }
        $this->assertSame([0, 1, 2], self::seqs($got), 'a caller iterating gets the three frames');
        self::feed($session, 1600, 3200, 800);
        self::finish($session);
        $this->assertSame('eof', $session->doneReason);
        [$heard, , , $paths] = self::took($server, [0 => 1600]);
        $this->assertSame('/x?resend=30000&resume_from=1600&last_seq=2', $paths[1]);
        $this->assertSame(hash('sha256', self::audio(0, 3200)), hash('sha256', $heard));

        $server = new WsServer(['detail' => true, 'connections' => [$held, self::served()]]);
        $session = RealtimeSession::connect('s', $server->url('/x'));
        self::feed($session, 0, 1600, 800);
        usleep(300_000);
        self::feed($session, 1600, 3200, 800);
        $this->assertSame([0, 1, 2], self::seqs($session->poll(0.0)), 'a caller that only sent gets them from its first poll, the close already read');
        $this->assertSame([], self::through($session, 2.5));
        self::finish($session);
        $this->assertSame('eof', $session->doneReason);
        [$heard, , , $paths] = self::took($server, [0 => 1600]);
        $this->assertSame('/x?resend=30000&resume_from=1600&last_seq=2', $paths[1]);
        $this->assertSame(hash('sha256', self::audio(0, 3200)), hash('sha256', $heard));
    }

    public function testACloseBehindEightMegabytesOfUnreadFramesIsStillFoundByASend(): void
    {
        $frames = [self::READY];
        for ($i = 0; $i < 9; $i++) {
            $frames[] = self::committed(str_repeat(chr(97 + $i), 1024 * 1024), $i);
        }
        $frames[] = ['$waitBytes' => 4000];
        $frames[] = ['$close' => 1012, 'reason' => 'restart;taken=3000'];
        $server = new WsServer(['detail' => true, 'connections' => [['frames' => $frames, 'hold' => true], self::served()]]);
        $lost = [];
        $session = RealtimeSession::connect('s', $server->url('/x'), resendBufferBytes: 2000, bytesPerSecond: 64, onAudioLost: function (int $bytes) use (&$lost): void {
            $lost[] = $bytes;
        });
        for ($off = 0; $off < 4000; $off += 100) {
            $session->sendAudio(self::audio($off, 100));
            usleep(20_000);
        }
        $inbox = new \ReflectionProperty(RealtimeSession::class, 'inbox');
        $this->assertCount(8, $inbox->getValue($session), 'eight megabytes of frames wait for a poll, the ninth is not taken in');
        usleep(300_000);
        self::feed($session, 4000, 8000, 500);
        $this->assertSame([], $lost, 'the close behind them was found: 62 seconds of audio later nothing was let go');
        $this->assertCount(9, $inbox->getValue($session), 'and the frame before the close was kept for the application');
        $this->assertSame([0, 1, 2, 3, 4, 5, 6, 7, 8], self::seqs($session->poll(0.0)));
        $this->assertSame([], self::through($session, 2.5));
        self::feed($session, 8000, 8500, 500);
        self::finish($session);
        [, $by, , $paths] = self::took($server, []);
        $this->assertSame([], $lost);
        $this->assertSame('/x?resend=31250&resume_from=3000&last_seq=8', $paths[1]);
        $this->assertSame(hash('sha256', self::audio(3000, 5500)), hash('sha256', $by[1] ?? ''));
    }

    public function testNoTakenOrAFigureThatCannotBeResendsNothing(): void
    {
        foreach (['restart', 'restart;taken=abc', 'restart;taken=999999'] as $reason) {
            $server = new WsServer(['detail' => true, 'connections' => [self::restart(3200, $reason), self::served()]]);
            $lost = [];
            $session = RealtimeSession::connect('s', $server->url('/x'), onAudioLost: function (int $bytes) use (&$lost): void {
                $lost[] = $bytes;
            });
            self::feed($session, 0, 3200, 800);
            $this->assertSame([], self::through($session, 2.0), $reason);
            self::feed($session, 3200, 4800, 800);
            self::finish($session);
            [, $by, , $paths] = self::took($server, []);
            $this->assertSame(hash('sha256', self::audio(3200, 1600)), hash('sha256', $by[1]), "only the audio sent after the close ({$reason})");
            $this->assertSame('/x?resend=30000', $paths[1], 'and no start is stated');
            $this->assertSame([], $lost);
        }
    }

    public function testAReconnectToldToTryAgainGoesOnPastThreeTriesWaitsRetryAfterAndTheStreamIsWhole(): void
    {
        $this->set('lostWaitsS', [0.02, 0.02, 0.02, 0.02, 0.02, 0.02]);
        $server = new WsServer(['detail' => true, 'connections' => [
            self::restart(3200, 'restart;taken=2000'),
            self::again('0'), self::again('0'), self::again('1'), self::again('0'), self::again(),
            self::served(),
        ]]);
        $session = RealtimeSession::connect('s', $server->url());
        self::feed($session, 0, 3200, 800);
        $this->assertSame([], self::through($session, 1.6));
        self::feed($session, 3200, 8000, 800);
        $this->assertSame([], self::through($session, 2.0));
        $this->assertFalse($session->ended(), 'five tries told to come back, then let in');
        self::feed($session, 8000, 24000, 800);
        self::finish($session);
        [$heard, $by] = self::took($server, [0 => 2000]);
        $this->assertSame(hash('sha256', self::audio(0, 24000)), hash('sha256', $heard));
        $this->assertSame(22000, strlen($by[6]), 'all of it on the seventh connection, none before Retry-After: 1 was over');
    }

    public function testAReconnectToldToTryAgainPastTheLongScheduleEndsAsEngineLost(): void
    {
        $this->set('lostWaitsS', [0.02, 0.02]);
        $server = new WsServer(['connections' => [self::restart(64, 'restart;taken=0'), self::again('0'), self::again('0'), self::again('0'), self::served()]]);
        $session = RealtimeSession::connect('s', $server->url());
        $session->sendAudio(self::audio(0, 64));
        try {
            iterator_to_array($session->events());
            $this->fail('no exception');
        } catch (VocalStackException $e) {
            $this->assertSame('engine_lost', $e->errorCode);
            $this->assertStringContainsString('1012', $e->getMessage());
        }
    }

    private static function opened(WsServer $server): array
    {
        $at = [];
        foreach ($server->received() as $f) {
            if ($f['op'] === 0) {
                $at[$f['conn']] = $f['t'];
            }
        }
        return $at;
    }

    public function testA503WithRetryAfterIsTriedAgainAfterThatLongWhateverTheScheduleSays(): void
    {
        $this->set('lostWaitsS', [5.0, 5.0, 5.0]);
        $server = new WsServer(['detail' => true, 'connections' => [
            self::restart(800, 'restart;taken=800'),
            self::again('1'), self::again('1'), self::again('1'),
            self::served(),
        ]]);
        $session = RealtimeSession::connect('s', $server->url());
        self::feed($session, 0, 800, 800);
        $this->assertSame([], self::through($session, 6.5));
        $this->assertFalse($session->ended(), 'three tries told to come back in a second, then let in');
        self::feed($session, 800, 1600, 800);
        self::finish($session);
        [$heard] = self::took($server, [0 => 800]);
        $this->assertSame(hash('sha256', self::audio(0, 1600)), hash('sha256', $heard));
        $at = self::opened($server);
        $this->assertCount(5, $at);
        foreach ([2, 3, 4] as $i) {
            $gap = $at[$i] - $at[$i - 1];
            $this->assertTrue($gap >= 0.95 && $gap < 1.7, "each wait is Retry-After, spread upward by 30% at most ({$gap} s)");
        }
        $whole = $at[4] - $at[1];
        $this->assertTrue($whole >= 2.9 && $whole < 4.5, "back about 3 s after the first refusal ({$whole} s)");
    }

    public function testA503WithoutRetryAfterFollowsTheScheduleWhichA503WithOneDidNotMoveOn(): void
    {
        $this->set('lostWaitsS', [0.3, 1.5]);
        $server = new WsServer(['detail' => true, 'connections' => [
            self::restart(800, 'restart;taken=800'),
            self::again('1'), self::again(), self::again(),
            self::served(),
        ]]);
        $session = RealtimeSession::connect('s', $server->url());
        self::feed($session, 0, 800, 800);
        $this->assertSame([], self::through($session, 6.5));
        $this->assertFalse($session->ended());
        self::finish($session);
        $at = self::opened($server);
        $this->assertCount(5, $at);
        $gaps = [$at[2] - $at[1], $at[3] - $at[2], $at[4] - $at[3]];
        $said = implode(', ', $gaps);
        $this->assertTrue($gaps[0] >= 0.95 && $gaps[0] < 1.7, "Retry-After: 1 ({$said})");
        $this->assertTrue($gaps[1] >= 0.2 && $gaps[1] < 0.8, "the schedule's first wait, 0.3 s ({$said})");
        $this->assertTrue($gaps[2] >= 1.0 && $gaps[2] < 2.5, "the schedule's second wait, 1.5 s ({$said})");
    }

    public function testRefusalsWithRetryAfterAreNotCountedAgainstTheScheduleAndEndWhenTheTotalWaitIsUp(): void
    {
        $this->set('lostWaitsS', [0.02]);
        $this->set('refusedTotalS', 2.5);
        $server = new WsServer(['connections' => array_merge([self::restart(64, 'restart;taken=0')], array_fill(0, 8, self::again('1')))]);
        $session = RealtimeSession::connect('s', $server->url());
        $session->sendAudio(self::audio(0, 64));
        $t0 = microtime(true);
        try {
            iterator_to_array($session->events());
            $this->fail('no exception');
        } catch (VocalStackException $e) {
            $this->assertSame('engine_lost', $e->errorCode);
        }
        $whole = microtime(true) - $t0;
        $this->assertTrue($whole >= 3.0 && $whole < 5.5, "about 1 s to the first try, then tries a second apart until the 2.5 s were up, more than the schedule's one wait ({$whole} s)");
    }

    public function testRefusalsWithALongRetryAfterEndWithinTheTotalWait(): void
    {
        $this->set('refusedTotalS', 0.4);
        $server = new WsServer(['connections' => [self::restart(64, 'restart;taken=0'), self::again('600'), self::again('600'), self::again('600')]]);
        $session = RealtimeSession::connect('s', $server->url());
        $session->sendAudio(self::audio(0, 64));
        $t0 = microtime(true);
        try {
            iterator_to_array($session->events());
            $this->fail('no exception');
        } catch (VocalStackException $e) {
            $this->assertSame('engine_lost', $e->errorCode);
        }
        $this->assertLessThan(4.0, microtime(true) - $t0);
    }

    public function testAPollNeverWaitsLongerThanAskedWhileReconnectingAndCloseEndsTheSessionAtOnce(): void
    {
        $server = new WsServer(['connections' => [self::restart(64, 'restart;taken=64'), self::again('60'), self::served()]]);
        $session = RealtimeSession::connect('s', $server->url());
        $session->sendAudio(self::audio(0, 64));
        self::through($session, 1.8);
        $this->assertFalse($session->ended(), 'refused once, now waiting a minute');
        $t0 = microtime(true);
        $this->assertSame([], $session->poll(0.0));
        $this->assertLessThan(0.05, microtime(true) - $t0, 'a poll with no timeout does not sleep');
        $t0 = microtime(true);
        $this->assertSame([], $session->poll(0.3));
        $this->assertEqualsWithDelta(0.3, microtime(true) - $t0, 0.15, 'a poll sleeps its own timeout');
        $session->sendAudio(self::audio(64, 64));
        $t0 = microtime(true);
        $session->close();
        $this->assertSame([], iterator_to_array($session->events()));
        $this->assertLessThan(0.5, microtime(true) - $t0);
        $this->assertTrue($session->ended());
    }

    public function testAudioSentWhileWaitingPastTheKeptSizeIsRefusedAndReportedAndWhatWasKeptArrivesWhole(): void
    {
        $this->set('lostWaitsS', [1.0, 0.05, 0.05, 0.05]);
        $this->set('steadyS', 0.1);
        $server = new WsServer(['detail' => true, 'connections' => [
            ['frames' => [self::READY, ['$delayMs' => 200], ['$drop' => true]]],
            self::served(),
        ]]);
        $lost = [];
        $session = RealtimeSession::connect('s', $server->url(), onAudioLost: function (int $bytes) use (&$lost): void {
            $lost[] = $bytes;
        });
        usleep(500_000);
        $mb = 1024 * 1024;
        for ($i = 0; $i < 20; $i++) {
            $session->sendAudio(str_repeat(chr(65 + $i), $mb));
        }
        self::through($session, 2.5);
        $this->assertFalse($session->ended());
        self::finish($session);
        [, $by] = self::took($server, []);
        $this->assertSame(4 * $mb, strlen($by[1] ?? ''), 'four megabytes are kept');
        $this->assertSame('ABCD', $by[1][0] . $by[1][$mb] . $by[1][2 * $mb] . $by[1][3 * $mb], 'the first four, in order');
        $this->assertSame(array_fill(0, 16, $mb), $lost, 'twenty megabytes could not be sent, sixteen were refused, each said as it was refused');
    }

    public function testAFileSessionRestartedReadsTheFileAgainFromByteNAndTheServerHearsItOnceWholeWithItsEof(): void
    {
        $total = 3 * 1024 * 1024;
        $whole = self::whole($total);
        $path = tempnam(sys_get_temp_dir(), 'vsfile');
        file_put_contents($path, $whole);
        try {
            foreach (['bytes', 'a path', 'a stream'] as $kind) {
                foreach ([['mid-way', 1024 * 1024, 1024 * 1024 - 1001], ['after its last byte', $total, 2 * 1024 * 1024 + 7]] as [$when, $after, $taken]) {
                    $source = match ($kind) {
                        'bytes' => Upload::bytes($whole),
                        'a path' => $path,
                        'a stream' => fopen($path, 'rb'),
                    };
                    $server = new WsServer(['detail' => true, 'connections' => [self::restart($after, "restart;taken={$taken}", 50), self::served()]]);
                    $session = RealtimeSession::connect('s', $server->url('/x'), resendBufferBytes: 0);
                    $session->sendFile($source, 65536);
                    foreach ($session as $ev) {
                    }
                    $this->assertSame('eof', $session->doneReason, "{$kind}, {$when}");
                    [$heard, $by, $texts, $paths] = self::took($server, [0 => $taken]);
                    $this->assertSame(hash('sha256', $whole), hash('sha256', $heard), "{$kind}, {$when}");
                    $this->assertSame("/x?resume_from={$taken}", $paths[1]);
                    $this->assertSame([['eof', $total - $taken]], $texts[1]);
                }
            }
        } finally {
            @unlink($path);
        }
    }

    public function testAStreamThatCannotBeReadAgainEndsASessionThatKeepsNothingWithAClearErrorAndIsSentAgainFromTheKeptAudioOtherwise(): void
    {
        $total = 3 * 1024 * 1024;
        $whole = self::whole($total);
        $path = tempnam(sys_get_temp_dir(), 'vsfile');
        file_put_contents($path, $whole);
        try {
            $pipe = popen('cat ' . escapeshellarg($path) . ' 2>/dev/null', 'r');
            $server = new WsServer(['connections' => [self::restart(1024 * 1024, 'restart;taken=1000000', 50), self::served()]]);
            $session = RealtimeSession::connect('s', $server->url(), resendBufferBytes: 0);
            $t0 = microtime(true);
            try {
                $session->sendFile($pipe, 65536);
                foreach ($session as $ev) {
                }
                $this->fail('no exception');
            } catch (VocalStackException $e) {
                $this->assertSame('engine_lost', $e->errorCode);
                $this->assertStringContainsString('read only once', $e->getMessage());
            }
            $this->assertLessThan(10.0, microtime(true) - $t0);
            $this->assertTrue($session->ended());
            pclose($pipe);

            $pipe = popen('cat ' . escapeshellarg($path) . ' 2>/dev/null', 'r');
            $server = new WsServer(['detail' => true, 'connections' => [self::restart(1024 * 1024, 'restart;taken=1000001', 50), self::served()]]);
            $session = RealtimeSession::connect('s', $server->url('/x'), resendBufferBytes: 4 * 1024 * 1024);
            $session->sendFile($pipe, 65536);
            foreach ($session as $ev) {
            }
            $this->assertSame('eof', $session->doneReason);
            [$heard, , , $paths] = self::took($server, [0 => 1000001]);
            $this->assertSame(hash('sha256', $whole), hash('sha256', $heard), 'sent again from the kept audio');
            $this->assertSame('/x?resend=65536&resume_from=1000001', $paths[1]);
            pclose($pipe);
        } finally {
            @unlink($path);
        }
    }

    public function testAFileSessionWhoseSocketEndsWithNoByteNamedSendsTheWholeFileAgain(): void
    {
        $this->set('lostWaitsS', [0.05, 0.05, 0.05, 0.05]);
        $total = 400000;
        $whole = self::audio(0, $total);
        foreach (['restart' => ['$close' => 1012, 'reason' => 'restart'], 'a dropped connection' => ['$drop' => true]] as $how => $end) {
            $server = new WsServer(['detail' => true, 'connections' => [['frames' => [self::READY, ['$waitBytes' => 50000], $end]], self::served()]]);
            $session = RealtimeSession::connect('s', $server->url('/x'), resendBufferBytes: 0, inputKind: 'file');
            $session->sendFile(Upload::bytes($whole), 65536);
            foreach ($session as $ev) {
            }
            $this->assertSame('eof', $session->doneReason, $how);
            [, $by, $texts, $paths] = self::took($server, []);
            $this->assertSame(hash('sha256', $whole), hash('sha256', $by[1] ?? ''), "{$how}: the next socket gets the file from its first byte");
            $this->assertSame('/x', $paths[1], "{$how}: no start is stated");
            $this->assertSame([['eof', $total]], $texts[1], "{$how}: eof at its end");
        }

        $server = new WsServer(['detail' => true, 'connections' => [['frames' => [self::READY, ['$waitBytes' => 50000], ['$close' => 1012, 'reason' => 'restart']]], self::served()]]);
        $session = RealtimeSession::connect('s', $server->url('/x'), resendBufferBytes: 0);
        $session->sendFile(Upload::bytes($whole), 65536);
        foreach ($session as $ev) {
        }
        [, $by] = self::took($server, []);
        $this->assertSame(hash('sha256', substr($whole, $total - strlen($by[1]))), hash('sha256', $by[1]), 'a live session fed from a file goes on from where it was, as before');
        $this->assertLessThan($total, strlen($by[1]));
    }

    public function testAFileSessionWithASourceThatCanBeReadOnlyOnceEndsWithAClearErrorWhenNoByteIsNamed(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'vsfile');
        file_put_contents($path, self::audio(0, 400000));
        $pipe = popen('cat ' . escapeshellarg($path) . ' 2>/dev/null', 'r');
        try {
            $server = new WsServer(['connections' => [['frames' => [self::READY, ['$waitBytes' => 50000], ['$close' => 1012, 'reason' => 'restart']]], self::served()]]);
            $session = RealtimeSession::connect('s', $server->url(), resendBufferBytes: 0, inputKind: 'file');
            try {
                $session->sendFile($pipe, 65536);
                foreach ($session as $ev) {
                }
                $this->fail('no exception');
            } catch (VocalStackException $e) {
                $this->assertSame('engine_lost', $e->errorCode);
                $this->assertStringContainsString('read only once', $e->getMessage());
            }
            $this->assertTrue($session->ended());
        } finally {
            pclose($pipe);
            @unlink($path);
        }
    }

    public function testSendFileReadsWhatItCouldReadBeforeAStreamWrapperPathAndAPipeThroughALostSocket(): void
    {
        $whole = self::whole(131072);
        $server = new WsServer(['detail' => true, 'connections' => [self::served()]]);
        $session = RealtimeSession::connect('s', $server->url('/x'), resendBufferBytes: 0);
        $session->sendFile('data://application/octet-stream;base64,' . base64_encode($whole), 65536);
        foreach ($session as $ev) {
        }
        $this->assertSame('eof', $session->doneReason);
        [$heard, , , $paths] = self::took($server, []);
        $this->assertSame(hash('sha256', $whole), hash('sha256', $heard), 'a path that is a stream wrapper, as before');
        $this->assertSame('/x', $paths[0], 'a session that keeps nothing does not say it can send again');

        $this->set('lostWaitsS', [0.05, 0.05, 0.05, 0.05]);
        $this->set('steadyS', 0.0);
        $total = 3 * 1024 * 1024;
        $whole = self::whole($total);
        $path = tempnam(sys_get_temp_dir(), 'vsfile');
        file_put_contents($path, $whole);
        $pipe = popen('cat ' . escapeshellarg($path) . ' 2>/dev/null', 'r');
        try {
            $server = new WsServer(['detail' => true, 'connections' => [
                ['frames' => [self::READY, ['$waitBytes' => 1024 * 1024], ['$drop' => true]]],
                self::served(),
            ]]);
            $session = RealtimeSession::connect('s', $server->url(), resendBufferBytes: 0);
            $session->sendFile($pipe, 65536);
            foreach ($session as $ev) {
            }
            $this->assertSame('eof', $session->doneReason, 'a pipe goes on through a lost socket, as before');
            [, $by] = self::took($server, []);
            $this->assertGreaterThan(0, strlen($by[1] ?? ''));
            $this->assertSame(hash('sha256', substr($whole, $total - strlen($by[1]))), hash('sha256', $by[1]), 'the next socket gets one run of the file to its end, the chunk whose write failed included');
        } finally {
            pclose($pipe);
            @unlink($path);
        }
    }

    public function testAfterTheSessionEndedSendingAudioDoesNothing(): void
    {
        $server = new WsServer(['connections' => [self::served()]]);
        $lost = [];
        $session = RealtimeSession::connect('s', $server->url(), onAudioLost: function (int $bytes) use (&$lost): void {
            $lost[] = $bytes;
        });
        $session->sendAudio(self::audio(0, 800));
        self::finish($session);
        $before = memory_get_usage();
        for ($i = 0; $i < 8; $i++) {
            $session->sendAudio(str_repeat('a', 1024 * 1024));
        }
        $this->assertSame([], $lost);
        $this->assertLessThan(1024 * 1024, memory_get_usage() - $before, 'nothing is kept');
    }
}

final class MidFile
{
    public static string $data = '';
    public static int $at = 0;
    public static ?\Closure $hit = null;
    public mixed $context = null;
    private int $pos = 0;

    public function stream_open(string $path, string $mode): bool
    {
        $this->pos = 0;
        return true;
    }

    public function stream_read(int $count): string
    {
        if (self::$hit !== null && $this->pos >= self::$at) {
            $hit = self::$hit;
            self::$hit = null;
            $hit();
        }
        $out = substr(self::$data, $this->pos, $count);
        $this->pos += strlen($out);
        return $out;
    }

    public function stream_eof(): bool
    {
        return $this->pos >= strlen(self::$data);
    }

    public function stream_tell(): int
    {
        return $this->pos;
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        $this->pos = match ($whence) {
            SEEK_SET => $offset,
            SEEK_CUR => $this->pos + $offset,
            default => strlen(self::$data) + $offset,
        };
        return true;
    }

    public function stream_stat(): array
    {
        return ['size' => strlen(self::$data), 'mtime' => 1];
    }
}
