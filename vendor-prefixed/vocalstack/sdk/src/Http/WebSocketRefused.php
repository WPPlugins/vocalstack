<?php

declare(strict_types=1);

namespace VocalStack\WP\Vendor\VocalStack\Http;

final class WebSocketRefused extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        ?\Throwable $previous = null,
        public readonly ?string $retryAfter = null,
    ) {
        parent::__construct("the upgrade was refused ({$status})", 0, $previous);
    }
}
