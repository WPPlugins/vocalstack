<?php

declare(strict_types=1);

namespace VocalStack\WP\Vendor\VocalStack\Tests;

use PHPUnit\Framework\TestCase;
use VocalStack\WP\Vendor\VocalStack\Http\HttpResponse;
use VocalStack\WP\Vendor\VocalStack\RealtimeSession;
use VocalStack\WP\Vendor\VocalStack\Tests\Support\FakeHttpClient;
use VocalStack\WP\Vendor\VocalStack\Tests\Support\WsServer;
use VocalStack\WP\Vendor\VocalStack\Upload;
use VocalStack\WP\Vendor\VocalStack\VocalStack;
use VocalStack\WP\Vendor\VocalStack\VocalStackException;

use function VocalStack\WP\Vendor\VocalStack\paceRealtime;

final class RealtimeTest extends TestCase
{
    private static function committed(int $seq, string $text): array
    {
        return ['type' => 'transcript.committed', 'segment' => ['seq' => $seq, 'start' => $seq, 'end' => $seq + 1, 'text' => $text, 'speaker' => 0, 'words' => []]];
    }

    private static function done(string $reason = 'eof'): array
    {
        return ['type' => 'session.done', 'reason' => $reason, 'stats' => ['audioS' => 1, 'processingS' => 0.5, 'realtimeFactor' => 2]];
    }

    private static function connectError(array $scenario, float $deadline = 5.0): VocalStackException
    {
        $server = new WsServer($scenario);
        try {
            RealtimeSession::connect('s1', $server->url(), readyDeadline: $deadline);
        } catch (VocalStackException $e) {
            return $e;
        }
        self::fail('connected');
    }

    public function testARefusedUpgradeIsReadFromItsBody(): void
    {
        $this->assertSame('capacity_exceeded', self::connectError(['rejectUpgrade' => ['status' => 503]])->errorCode);
        $e = self::connectError(['rejectUpgrade' => ['status' => 503, 'body' => ['code' => 'unavailable', 'message' => 'waking', 'data' => ['retryable' => true]]]]);
        $this->assertSame('unavailable', $e->errorCode);
        $this->assertSame(503, $e->status);
        $e = self::connectError(['rejectUpgrade' => ['status' => 410, 'body' => ['code' => 'session_expired', 'message' => 'late', 'data' => ['retryable' => false]]]]);
        $this->assertSame('session_expired', $e->errorCode);
        $this->assertSame('late', $e->getMessage());
        $this->assertSame('capacity_exceeded', self::connectError(['rejectUpgrade' => ['status' => 502, 'body' => '<html>']])->errorCode);
    }

    public function testAnUnansweredUpgradeIsCapacityExceeded(): void
    {
        $e = self::connectError(['hang' => 3], 0.5);
        $this->assertSame('capacity_exceeded', $e->errorCode);
        $this->assertTrue($e->retryable);
    }

    public function testSilenceBeforeAnyFrameIsCapacityExceededAfterLoadingItIsEngineUnavailable(): void
    {
        $e = self::connectError(['frames' => [['$delayMs' => 1500]]], 0.4);
        $this->assertSame('capacity_exceeded', $e->errorCode);
        $e = self::connectError(['frames' => [['type' => 'session.loading', 'stage' => 'model'], ['$delayMs' => 1500]]], 0.4);
        $this->assertSame('engine_unavailable', $e->errorCode);
    }

    public function testLoadingHeartbeatsReArmTheDeadline(): void
    {
        $server = new WsServer(['frames' => [
            ['type' => 'session.loading', 'stage' => 'download'], ['$delayMs' => 300],
            ['type' => 'session.loading', 'stage' => 'download'], ['$delayMs' => 300],
            ['type' => 'session.loading', 'stage' => 'model'], ['$delayMs' => 300],
            ['type' => 'session.ready'], self::done(),
        ]]);
        $session = RealtimeSession::connect('s1', $server->url(), readyDeadline: 0.5);
        $this->assertSame([], iterator_to_array($session->events(), false));
        $this->assertSame('eof', $session->doneReason);
    }

    public function testQueuedFramesReachOnFrameAndReArmTheDeadline(): void
    {
        $server = new WsServer(['frames' => [
            ['type' => 'session.queued', 'position' => 2, 'waitedS' => 0, 'bufferedS' => 0, 'droppedS' => 0], ['$delayMs' => 300],
            ['type' => 'session.queued', 'position' => 1, 'waitedS' => 0.3, 'bufferedS' => 0, 'droppedS' => 0], ['$delayMs' => 300],
            ['type' => 'session.ready'], self::done(),
        ]]);
        $queued = [];
        $session = RealtimeSession::connect('s1', $server->url(), readyDeadline: 0.5, onFrame: function (array $f) use (&$queued): void {
            if ($f['type'] === 'session.queued') {
                $queued[] = $f['position'];
            }
        });
        $this->assertSame([2, 1], $queued);
        $this->assertSame([], iterator_to_array($session->events(), false));
        $this->assertSame('eof', $session->doneReason);
    }

    public function testAnErrorBeforeReadyAndCloseBeforeReady(): void
    {
        $e = self::connectError(['frames' => [['type' => 'error', 'code' => 'invalid_options', 'message' => 'bad', 'retryable' => false]]]);
        $this->assertSame('invalid_options', $e->errorCode);
        $this->assertSame('engine_unavailable', self::connectError(['frames' => []])->errorCode);
    }

    public function testAnErrorFrameEndsIterationAndRaisesAgain(): void
    {
        $server = new WsServer(['frames' => [
            ['type' => 'session.ready'], self::committed(0, 'before'),
            ['type' => 'error', 'code' => 'slow_consumer', 'message' => 'behind', 'retryable' => true], ['$close' => true],
        ]]);
        $session = RealtimeSession::connect('s1', $server->url());
        $seen = [];
        try {
            foreach ($session as $ev) {
                $seen[] = $ev['segment']['text'];
            }
            $this->fail('no exception');
        } catch (VocalStackException $e) {
            $this->assertSame('slow_consumer', $e->errorCode);
            $this->assertTrue($e->retryable);
        }
        $this->assertSame(['before'], $seen);
        $this->expectException(VocalStackException::class);
        iterator_to_array($session->events());
    }

    public function testASocketThatClosesWithNoSessionDoneIsEngineLost(): void
    {
        $server = new WsServer(['frames' => [['type' => 'session.ready'], self::committed(0, 'before the loss'), ['$close' => true]]]);
        $session = RealtimeSession::connect('s1', $server->url());
        $seen = [];
        try {
            foreach ($session as $ev) {
                $seen[] = $ev['segment']['text'];
            }
            $this->fail('a lost engine ended quietly');
        } catch (VocalStackException $e) {
            $this->assertSame('engine_lost', $e->errorCode);
            $this->assertTrue($e->retryable);
        }
        $this->assertSame(['before the loss'], $seen, 'what came before the loss is still read');
        $this->assertNull($session->doneReason);
        $this->assertTrue($session->ended());
    }

    public function testASocketClosedByCloseEndsQuietly(): void
    {
        $server = new WsServer(['frames' => [['type' => 'session.ready'], ['$waitEof' => true], self::done()]]);
        $session = RealtimeSession::connect('s1', $server->url());
        $session->close();
        $this->assertSame([], iterator_to_array($session->events()));
    }

    public function testWhatTheClientSends(): void
    {
        $server = new WsServer(['frames' => [['type' => 'session.ready'], ['$waitEof' => true], self::done()]]);
        $session = RealtimeSession::connect('s1', $server->url());
        $session->sendAudio(str_repeat("\0", 6400));
        $session->update(latencyMode: 'fast', translate: ['fr', 'de']);
        $session->cancel();
        $session->sendFile(Upload::bytes(str_repeat('a', 600 * 1024)));
        foreach ($session as $ev) {
        }
        $session->close();
        $session->sendAudio('late');
        $got = array_map(
            static fn (array $f) => $f['op'] === 1 ? $f['payload'] : "binary:{$f['payload']}",
            array_values(array_filter($server->received(), static fn ($f) => $f['op'] === 1 || $f['op'] === 2)),
        );
        $this->assertSame([
            'binary:6400',
            '{"type":"session.update","latencyMode":"fast","translate":["fr","de"]}',
            '{"type":"cancel"}',
            'binary:262144', 'binary:262144', 'binary:90112',
            '{"type":"eof"}',
        ], $got);
        $this->assertSame('eof', $session->doneReason);
    }

    public function testRealtimeConnectCreatesTheSessionThenOpensItsSocket(): void
    {
        $server = new WsServer(['frames' => [['type' => 'session.ready'], ['$waitEof' => true],
            ['type' => 'transcript.progress', 'processedS' => 1.0, 'totalS' => 2.0], self::committed(0, 'one'),
            ['type' => 'stream.pull'], ['type' => 'transcript.shiny'], self::committed(1, 'two'), self::done()]]);
        $http = new FakeHttpClient([static fn (array $call) => new HttpResponse(200, [], (string) json_encode([
            'sessionId' => 'fx', 'streamUrl' => $server->url(), 'expiresAt' => '2026-10-19T00:00:00Z',
        ]))]);
        $vs = new VocalStack(apiKey: 'vs_key_x', baseUrl: 'http://api.test', httpClient: $http);
        $progress = [];
        $commits = [];
        $result = $vs->realtime->transcribeFile(
            Upload::bytes('RIFF....'),
            ['spokenLanguage' => 'en', 'latencyMode' => null],
            onProgress: function (array $p) use (&$progress): void {
                $progress[] = $p['processedS'];
            },
            onCommit: function (array $s) use (&$commits): void {
                $commits[] = $s['seq'];
            },
        );
        $this->assertSame('http://api.test/v1/realtime/sessions', $http->calls[0]['url']);
        $this->assertSame(['input' => ['kind' => 'file'], 'spokenLanguage' => 'en'], json_decode($http->calls[0]['content'], true));
        $this->assertSame('one two', $result->text());
        $this->assertSame('eof', $result->doneReason);
        $this->assertEquals([1.0], $progress);
        $this->assertSame([0, 1], $commits);
        $this->assertArrayNotHasKey('authorization', $server->request()['headers'], 'the stream URL is signed; no key on it');
    }

    private static function client(WsServer $server): VocalStack
    {
        $http = new FakeHttpClient([static fn (array $call) => new HttpResponse(200, [], (string) json_encode([
            'sessionId' => 'fx', 'streamUrl' => $server->url('/x'), 'expiresAt' => '2026-10-19T00:00:00Z',
        ]))]);
        return new VocalStack(apiKey: 'vs_key_x', baseUrl: 'http://api.test', httpClient: $http);
    }

    private static function paths(WsServer $server): array
    {
        return array_values(array_map(fn (array $f): string => $f['payload'], array_filter($server->received(), fn (array $f): bool => $f['op'] === 0)));
    }

    public function testAFileOrALinkTranscribedAgainAfterALostSocketGivesTheSecondRunAlone(): void
    {
        $ready = ['type' => 'session.ready'];
        $first = [$ready, self::committed(0, 'first 0'), self::committed(1, 'first 1'), self::committed(2, 'first 2')];
        $second = [self::committed(0, 'second 0'), self::committed(1, 'second 1'), self::committed(2, 'second 2'), self::committed(3, 'second 3'), self::committed(4, 'second 4'), self::done()];
        foreach (['file', 'url'] as $kind) {
            $server = new WsServer(['detail' => true, 'connections' => $kind === 'file'
                ? [['frames' => [...$first, ['$waitBytes' => 3000], ['$drop' => true]]], ['frames' => [$ready, ['$waitEof' => true], ...$second]]]
                : [['frames' => [...$first, ['$delayMs' => 200], ['$drop' => true]]], ['frames' => [$ready, ['$delayMs' => 200], ...$second]]]]);
            $commits = [];
            $onCommit = function (array $s) use (&$commits): void {
                $commits[] = $s['text'];
            };
            $vs = self::client($server);
            $result = $kind === 'file'
                ? $vs->realtime->transcribeFile(Upload::bytes(str_repeat('a', 3000)), onCommit: $onCommit)
                : $vs->realtime->transcribeUrl('https://example.test/a.mp3', onCommit: $onCommit);
            $this->assertSame('eof', $result->doneReason, $kind);
            $this->assertSame(['second 0', 'second 1', 'second 2', 'second 3', 'second 4'], array_column($result->segments, 'text'), $kind);
            $this->assertSame('second 0 second 1 second 2 second 3 second 4', $result->text(), $kind);
            $this->assertCount(8, $commits, 'the callback gets the lines of both runs');
            $paths = self::paths($server);
            $this->assertCount(2, $paths);
            $this->assertSame(['/x?refile=1', '/x?refile=1'], $paths, 'said on the first connect and on the reconnect: the helper starts its lines over when the run does; no last_seq, the run starts over');
        }
    }

    public function testACommittedLineReceivedASecondTimeWithTheSameSeqReplacesTheFirst(): void
    {
        $lines = [self::committed(0, 'zero'), self::committed(1, 'one'), self::committed(2, 'two'), self::committed(1, 'one again'), self::committed(2, 'two again'), self::committed(3, 'three'), self::done()];
        foreach (['file', 'url'] as $kind) {
            $server = new WsServer(['frames' => [['type' => 'session.ready'], $kind === 'file' ? ['$waitEof' => true] : ['$delayMs' => 200], ...$lines]]);
            $commits = [];
            $onCommit = function (array $s) use (&$commits): void {
                $commits[] = $s['text'];
            };
            $vs = self::client($server);
            $result = $kind === 'file'
                ? $vs->realtime->transcribeFile(Upload::bytes(str_repeat('a', 3000)), onCommit: $onCommit)
                : $vs->realtime->transcribeUrl('https://example.test/a.mp3', onCommit: $onCommit);
            $this->assertSame('eof', $result->doneReason, $kind);
            $this->assertSame([0, 1, 2, 3], array_column($result->segments, 'seq'), $kind);
            $this->assertSame(['zero', 'one again', 'two again', 'three'], array_column($result->segments, 'text'), $kind);
            $this->assertSame('zero one again two again three', $result->text(), $kind);
            $this->assertSame(['zero', 'one', 'two', 'one again', 'two again', 'three'], $commits, 'the callback gets every frame, also the repeated ones');
        }
    }

    public function testTheFirstConnectFollowsA503ThatCarriesRetryAfterSoManyTimesAndNoOther503(): void
    {
        $again = fn (?string $after): array => ['rejectUpgrade' => ['status' => 503, 'body' => ['code' => 'unavailable', 'message' => 'Try again in a moment.', 'data' => ['retryable' => true]], 'headers' => $after === null ? [] : ['Retry-After' => $after]]];
        $ready = ['frames' => [['type' => 'session.ready']]];
        $server = new WsServer(['detail' => true, 'connections' => [$again('1'), $ready]]);
        $t0 = microtime(true);
        RealtimeSession::connect('s', $server->url('/x'))->close();
        $took = microtime(true) - $t0;
        $this->assertCount(2, self::paths($server));
        $this->assertTrue($took >= 1.0 && $took < 2.5, "waited Retry-After: {$took}");

        $server = new WsServer(['detail' => true, 'connections' => [$again(null)]]);
        try {
            RealtimeSession::connect('s', $server->url('/x'));
            $this->fail('a 503 with no Retry-After is the connect\'s error, as before');
        } catch (VocalStackException $e) {
            $this->assertSame('unavailable', $e->errorCode);
        }
        $this->assertCount(1, self::paths($server));

        $server = new WsServer(['detail' => true, 'connections' => array_fill(0, 4, $again('0.05'))]);
        try {
            RealtimeSession::connect('s', $server->url('/x'));
            $this->fail('the tries are three');
        } catch (VocalStackException $e) {
            $this->assertSame('unavailable', $e->errorCode, 'the fourth refusal ends it; a fifth connect would have found no server');
        }
        $this->assertCount(4, self::paths($server), 'the first connect and three more tries');
    }

    public function testRefileIsSaidOnlyByAFileSessionThatCanSendItsFileAgain(): void
    {
        $path = function (array $connect): string {
            $server = new WsServer(['detail' => true, 'frames' => [['type' => 'session.ready']]]);
            $session = RealtimeSession::connect('s', $server->url('/x'), ...$connect);
            $session->close();
            return self::paths($server)[0];
        };
        $this->assertSame('/x?refile=1', $path(['inputKind' => 'file', 'resendBufferBytes' => 0, 'refile' => true]));
        $this->assertSame('/x', $path(['inputKind' => 'file', 'resendBufferBytes' => 0]), 'a file session whose source may be one that is read once');
        $this->assertSame('/x?resend=30000', $path(['refile' => true]), 'a live session');
        $this->assertSame('/x?refile=1', $path(['inputKind' => 'url', 'resendBufferBytes' => 0, 'refile' => true]), 'a link whose caller starts its lines over');
        $this->assertSame('/x', $path(['inputKind' => 'url', 'resendBufferBytes' => 0]), 'a link whose caller did not say so');

        $server = new WsServer(['detail' => true, 'frames' => [['type' => 'session.ready'], ['$waitEof' => true], self::done()]]);
        [$read, $write] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        fwrite($write, 'abc');
        fclose($write);
        self::client($server)->realtime->transcribeFile($read);
        $this->assertSame('/x', self::paths($server)[0], 'a source that can be read only once');
    }

    public function testPaceRealtimeYieldsEventsWhileItSends(): void
    {
        $server = new WsServer(['frames' => [['type' => 'session.ready'], ['$delayMs' => 100], self::committed(0, 'early'),
            ['$waitEof' => true], self::committed(1, 'late'), self::done()]]);
        $session = RealtimeSession::connect('s1', $server->url());
        $pcm = str_repeat("\0", 64000 / 2);
        $start = microtime(true);
        $texts = [];
        foreach (paceRealtime($session, $pcm, chunkSeconds: 0.1, speed: 2.0) as $ev) {
            $texts[] = $ev['segment']['text'];
        }
        $this->assertGreaterThanOrEqual(0.2, microtime(true) - $start, 'paced at 2x: about 0.25 s');
        $this->assertSame(['early', 'late'], $texts);
        $binary = array_filter($server->received(), static fn ($f) => $f['op'] === 2);
        $this->assertSame([6400, 6400, 6400, 6400, 6400], array_column(array_values($binary), 'payload'));
    }

    public function testPublishOpensTheGrantsSocketAndRefusesAnUpload(): void
    {
        $server = new WsServer(['frames' => [['type' => 'session.ready'], self::done('cancelled')]]);
        $vs = new VocalStack(apiKey: 'vs_key_x', baseUrl: 'http://api.test', httpClient: new FakeHttpClient([[200, null]]));
        $session = $vs->transcriptions->publish(['streamUrl' => $server->url(), 'transcription' => ['id' => 't1']]);
        $this->assertSame('t1', $session->sessionId);
        iterator_to_array($session);
        $this->assertSame('cancelled', $session->doneReason);
        try {
            $vs->transcriptions->publish(['transcription' => ['id' => 't1']]);
            $this->fail('no exception');
        } catch (VocalStackException $e) {
            $this->assertSame('invalid_state', $e->errorCode);
        }
    }

    public function testApiSocketsCarryTheCredentialAsAHeader(): void
    {
        $server = new WsServer(['frames' => [['type' => 'subscribe.ready', 'lastSeq' => 3]]]);
        $vs = new VocalStack(apiKey: 'vs_key_x', baseUrl: "http://127.0.0.1:{$server->port}", deviceId: 'dev1', httpClient: new FakeHttpClient([[200, null]]));
        $ws = $vs->transcriptions->subscribe('t 1', lang: 'fr');
        $this->assertSame([['type' => 'subscribe.ready', 'lastSeq' => 3]], iterator_to_array($ws->messages(), false));
        $req = $server->request();
        $this->assertSame('Bearer vs_key_x', $req['headers']['authorization']);
        $this->assertStringStartsWith('GET /v1/transcriptions/t%201/subscribe?lang=fr&device=dev1 ', $req['head']);
    }
}
