<?php

declare(strict_types=1);

namespace VocalStack\WP\Vendor\VocalStack\Tests;

use PHPUnit\Framework\TestCase;
use VocalStack\WP\Vendor\VocalStack\RealtimeSession;
use VocalStack\WP\Vendor\VocalStack\Tests\Support\FakeHttpClient;
use VocalStack\WP\Vendor\VocalStack\Tests\Support\WsServer;
use VocalStack\WP\Vendor\VocalStack\VocalStack;
use VocalStack\WP\Vendor\VocalStack\VocalStackException;

final class OpenEnumsTest extends TestCase
{
    private static function committed(): array
    {
        return ['type' => 'transcript.committed', 'segment' => ['seq' => 0, 'start' => 0, 'end' => 1, 'text' => 'hello', 'speaker' => 0, 'words' => []]];
    }

    private static function tx(array $over): array
    {
        return $over + [
            'id' => 't1', 'code' => 'tx-1', 'name' => 't1', 'kind' => 'transcription', 'source' => ['kind' => 'mic'],
            'lifecycle' => 'active', 'ownerPrincipalId' => 'p', 'shareUrl' => '', 'settings' => [], 'state' => 'idle',
            'createdAt' => '2026-10-12T00:00:00Z', 'updatedAt' => '2026-10-12T00:00:00Z',
        ];
    }

    public function testARestResponseWithUnknownEnumValuesIsReturnedAsSent(): void
    {
        $http = new FakeHttpClient([[200, self::tx(['state' => 'teleporting', 'lifecycle' => 'frozen', 'source' => ['kind' => 'carrier_pigeon']])]]);
        $vs = new VocalStack(apiKey: 'vs_key_x', baseUrl: 'http://api.test', httpClient: $http);
        $t = $vs->transcriptions->get('t1');
        $this->assertSame('teleporting', $t['state']);
        $this->assertSame('frozen', $t['lifecycle']);
        $this->assertSame('carrier_pigeon', $t['source']['kind']);
    }

    public function testARestErrorWithAnUnknownCodeKeepsIt(): void
    {
        $http = new FakeHttpClient([[409, ['code' => 'brand_new_code', 'message' => 'new', 'data' => ['retryable' => false]]]]);
        $vs = new VocalStack(apiKey: 'vs_key_x', baseUrl: 'http://api.test', httpClient: $http);
        try {
            $vs->transcriptions->get('t1');
            $this->fail('no exception');
        } catch (VocalStackException $e) {
            $this->assertSame('brand_new_code', $e->errorCode);
        }
    }

    public function testParseServerFrameKeepsNewValuesAndSkipsNewTypes(): void
    {
        $f = RealtimeSession::parseServerFrame('{"type":"error","code":"brand_new_code","message":"m","retryable":true}');
        $this->assertSame('brand_new_code', $f['code']);
        $this->assertNull(RealtimeSession::parseServerFrame('{"type":"transcript.hologram","x":1}'));
    }

    public function testRealtimeNewValuesReachTheCallerAndNewFrameTypesAreSkipped(): void
    {
        $server = new WsServer(['frames' => [
            ['type' => 'session.loading', 'stage' => 'gpu_warmup'],
            ['type' => 'session.ready'],
            ['type' => 'transcript.hologram', 'x' => 1],
            self::committed(),
            ['type' => 'session.done', 'reason' => 'budget', 'stats' => ['audioS' => 1, 'processingS' => 0.5, 'realtimeFactor' => 2]],
        ]]);
        $seen = [];
        $session = RealtimeSession::connect('s1', $server->url(), onFrame: function (array $f) use (&$seen): void {
            $seen[] = $f;
        });
        $got = array_map(static fn ($e) => $e['type'], iterator_to_array($session->events(), false));
        $this->assertSame(['transcript.committed'], $got);
        $this->assertSame('budget', $session->doneReason);
        $this->assertContains('gpu_warmup', array_map(static fn ($f) => $f['stage'] ?? null, $seen));
        $this->assertNotContains('transcript.hologram', array_column($seen, 'type'));
    }

    public function testRealtimeErrorFrameWithAnUnknownCodeEndsTheSessionWithIt(): void
    {
        $server = new WsServer(['frames' => [
            ['type' => 'session.ready'], self::committed(),
            ['type' => 'error', 'code' => 'brand_new_code', 'message' => 'something new', 'retryable' => false], ['$close' => true],
        ]]);
        $session = RealtimeSession::connect('s1', $server->url());
        $seen = [];
        try {
            foreach ($session as $ev) {
                $seen[] = $ev['type'];
            }
            $this->fail('no exception');
        } catch (VocalStackException $e) {
            $this->assertSame('brand_new_code', $e->errorCode);
        }
        $this->assertSame(['transcript.committed'], $seen);
    }
}
