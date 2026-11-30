<?php

declare(strict_types=1);

namespace VocalStack\WP\Vendor\VocalStack\Resources;

final class Meta extends Group
{
    public function health(): array
    {
        return $this->t->json('GET', '/v1/health');
    }

    public function status(): array
    {
        return $this->t->json('GET', '/v1/status');
    }

    public function openapi(): array
    {
        return $this->t->json('GET', '/v1/openapi.json');
    }

    public function clientPolicy(string $client): array
    {
        return $this->t->json('GET', '/v1/clients/' . rawurlencode($client));
    }
}
