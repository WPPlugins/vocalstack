<?php

declare(strict_types=1);

namespace VocalStack\WP\Vendor\VocalStack\Tests;

use PHPUnit\Framework\TestCase;
use VocalStack\WP\Vendor\VocalStack\Tests\Support\FakeHttpClient;
use VocalStack\WP\Vendor\VocalStack\VocalStack;

final class PagingTest extends TestCase
{
    private static function client(array $pages): array
    {
        $http = new FakeHttpClient(array_map(static fn ($p) => [200, $p], $pages));
        return [new VocalStack(apiKey: 'vs_key_x', baseUrl: 'http://api.test', httpClient: $http), $http];
    }

    private static function tx(string $id): array
    {
        return [
            'id' => $id, 'code' => 'tx-1', 'name' => $id, 'kind' => 'transcription', 'source' => ['kind' => 'mic'],
            'lifecycle' => 'active', 'ownerPrincipalId' => 'p', 'shareUrl' => '', 'settings' => [], 'state' => 'idle',
            'createdAt' => '2026-10-12T00:00:00Z', 'updatedAt' => '2026-10-12T00:00:00Z',
        ];
    }

    public function testListFollowsNextCursorToTheLastPage(): void
    {
        [$vs, $http] = self::client([
            ['transcriptions' => [self::tx('t1'), self::tx('t2')], 'nextCursor' => 'c1'],
            ['transcriptions' => [self::tx('t3')]],
        ]);
        $got = $vs->transcriptions->list('all');
        $this->assertSame(['t1', 't2', 't3'], array_column($got, 'id'));
        $this->assertSame([null, 'c1'], [$http->query(0)['cursor'] ?? null, $http->query(1)['cursor'] ?? null]);
        $this->assertSame('all', $http->query(0)['lifecycle']);
        $this->assertSame('all', $http->query(1)['lifecycle']);
    }

    public function testListPageAsksForOnePage(): void
    {
        [$vs, $http] = self::client([['transcriptions' => [self::tx('t1')], 'nextCursor' => 'c9']]);
        $page = $vs->transcriptions->listPage(cursor: 'c8', limit: 100);
        $this->assertSame('c9', $page['nextCursor']);
        $this->assertCount(1, $http->calls);
        $this->assertSame(['c8', '100'], [$http->query(0)['cursor'], $http->query(0)['limit']]);
    }

    public function testListSendsTheSearchFilters(): void
    {
        [$vs, $http] = self::client([
            ['transcriptions' => [self::tx('t1') + ['shareCode' => 'abc']], 'nextCursor' => 'c1'],
            ['transcriptions' => [self::tx('t2') + ['shareCode' => 'def']]],
        ]);
        $got = $vs->transcriptions->list(
            shared: true, q: 'team meeting', site: 'youtube', language: 'en', kind: 'link', tag: 'Talks',
            createdAfter: '2026-01-01', createdBefore: new \DateTimeImmutable('2026-02-01T00:00:00Z'),
        );
        $this->assertSame(['abc', 'def'], array_column($got, 'shareCode'));
        $this->assertSame([null, 'c1'], [$http->query(0)['cursor'] ?? null, $http->query(1)['cursor'] ?? null]);
        foreach ([0, 1] as $i) {
            $q = $http->query($i);
            $this->assertSame(['true', 'team meeting', 'youtube', 'en', 'link', 'Talks'], [$q['shared'], $q['q'], $q['site'], $q['language'], $q['kind'], $q['tag']]);
            $this->assertSame(['2026-01-01', '2026-02-01T00:00:00+00:00'], [$q['createdAfter'], $q['createdBefore']]);
            $this->assertArrayNotHasKey('origin', $q);
        }
        [$vs, $http] = self::client([['transcriptions' => []]]);
        $vs->transcriptions->listPage(shared: false, origin: 'api', broadcast: 'b1', limit: 5);
        $this->assertEquals(['lifecycle' => 'active', 'limit' => '5', 'origin' => 'api', 'broadcast' => 'b1', 'shared' => 'false'], $http->query(0));
    }

    public function testHistoryStartsAfterASeqThenFollowTheCursor(): void
    {
        $ev = static fn (int $s) => ['seq' => $s, 'kind' => 'transcript.final', 'at' => '2026-10-12T00:00:00Z', 'payload' => []];
        [$vs, $http] = self::client([['events' => [$ev(4), $ev(5)], 'nextCursor' => '5'], ['events' => [$ev(6)]]]);
        $got = $vs->transcriptions->history('t1', after: 3, limit: 2);
        $this->assertStringStartsWith('http://api.test/v1/transcriptions/t1/history?', $http->calls[0]['url']);
        $this->assertSame([4, 5, 6], array_column($got, 'seq'));
        $this->assertSame('3', $http->query(0)['after']);
        $this->assertArrayNotHasKey('after', $http->query(1), 'never cursor and after together');
        $this->assertSame('5', $http->query(1)['cursor']);
    }
}
