<?php

declare(strict_types=1);

namespace VocalStack\WP\Vendor\VocalStack\Resources;

use VocalStack\WP\Vendor\VocalStack\Http\Transport;

final class Voices extends Group
{
    public function available(
        string $lang,
        ?string $transcription = null,
        ?string $listenerToken = null,
        ?string $shareCode = null,
        bool $asOwner = true,
    ): array {
        $query = Transport::listenerQuery($listenerToken, $shareCode) + ['lang' => $lang, 'transcription' => $transcription];
        return $this->t->json('GET', '/v1/voices/available', query: $query, anonymous: !$asOwner);
    }

    public function preview(string $voice, string $lang, ?string $format = null): string
    {
        $query = ['voice' => $voice, 'lang' => $lang, 'format' => $format];
        return $this->t->raw('GET', '/v1/voices/preview', query: $query, headers: ['accept' => '*/*'])->body;
    }
}
