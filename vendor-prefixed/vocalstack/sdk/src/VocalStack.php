<?php

declare(strict_types=1);

namespace VocalStack\WP\Vendor\VocalStack;

use VocalStack\WP\Vendor\VocalStack\Http\CurlHttpClient;
use VocalStack\WP\Vendor\VocalStack\Http\HttpClient;
use VocalStack\WP\Vendor\VocalStack\Http\Transport;
use VocalStack\WP\Vendor\VocalStack\Resources\Billing;
use VocalStack\WP\Vendor\VocalStack\Resources\Broadcasts;
use VocalStack\WP\Vendor\VocalStack\Resources\Connect;
use VocalStack\WP\Vendor\VocalStack\Resources\Corrections;
use VocalStack\WP\Vendor\VocalStack\Resources\Events;
use VocalStack\WP\Vendor\VocalStack\Resources\Languages;
use VocalStack\WP\Vendor\VocalStack\Resources\Me;
use VocalStack\WP\Vendor\VocalStack\Resources\Meta;
use VocalStack\WP\Vendor\VocalStack\Resources\Rtmp;
use VocalStack\WP\Vendor\VocalStack\Resources\Search;
use VocalStack\WP\Vendor\VocalStack\Resources\ShareLinks;
use VocalStack\WP\Vendor\VocalStack\Resources\SpeakerInvites;
use VocalStack\WP\Vendor\VocalStack\Resources\Speakers;
use VocalStack\WP\Vendor\VocalStack\Resources\Tags;
use VocalStack\WP\Vendor\VocalStack\Resources\Transcriptions;
use VocalStack\WP\Vendor\VocalStack\Resources\Uploads;
use VocalStack\WP\Vendor\VocalStack\Resources\Voices;

final class VocalStack
{
    public const VERSION = '2.5.1';

    public const DEFAULT_BASE_URL = Transport::DEFAULT_BASE_URL;

    public readonly string $baseUrl;
    public readonly Realtime $realtime;
    public readonly Broadcasts $broadcasts;
    public readonly Transcriptions $transcriptions;
    public readonly Uploads $uploads;
    public readonly Corrections $corrections;
    public readonly ShareLinks $shareLinks;
    public readonly Tags $tags;
    public readonly Speakers $speakers;
    public readonly SpeakerInvites $speakerInvites;
    public readonly Voices $voices;
    public readonly Search $search;
    public readonly Me $me;
    public readonly Connect $connect;
    public readonly Billing $billing;
    public readonly Languages $languages;
    public readonly Rtmp $rtmp;
    public readonly Events $events;
    public readonly Meta $meta;

    public function __construct(
        ?string $apiKey = null,
        ?string $baseUrl = null,
        mixed $token = null,
        ?string $actingPrincipal = null,
        ?string $deviceId = null,
        int $maxRetries = 2,
        float $timeout = 300.0,
        float $readyDeadline = RealtimeSession::DEFAULT_READY_DEADLINE_S,
        ?HttpClient $httpClient = null,
    ) {
        $t = new Transport(
            $baseUrl,
            $apiKey === '' ? null : $apiKey,
            $token,
            $httpClient ?? new CurlHttpClient($timeout),
            actingPrincipal: $actingPrincipal,
            deviceId: $deviceId,
            maxRetries: $maxRetries,
        );
        $this->baseUrl = $t->baseUrl;
        $this->realtime = new Realtime($t, $readyDeadline);
        $this->broadcasts = new Broadcasts($t);
        $this->transcriptions = new Transcriptions($t, $readyDeadline);
        $this->uploads = new Uploads($t);
        $this->corrections = new Corrections($t);
        $this->shareLinks = new ShareLinks($t);
        $this->tags = new Tags($t);
        $this->speakers = new Speakers($t);
        $this->speakerInvites = new SpeakerInvites($t);
        $this->voices = new Voices($t);
        $this->search = new Search($t);
        $this->me = new Me($t);
        $this->connect = new Connect($t);
        $this->billing = new Billing($t);
        $this->languages = new Languages($t);
        $this->rtmp = new Rtmp($t);
        $this->events = new Events($t);
        $this->meta = new Meta($t);
    }
}
