<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Data;

use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferRecord;

final readonly class OfferDiscoveryPage
{
    /** @param list<OfferRecord> $offers */
    public function __construct(
        public array $offers,
        public ?string $nextCursor,
    ) {}
}
