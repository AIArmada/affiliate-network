<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Catalog\Api;

final readonly class OfferDiscoveryPage
{
    /** @param list<OfferRecord> $offers */
    public function __construct(
        public array $offers,
        public ?string $nextCursor,
    ) {}
}
