<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Catalog\Api;

interface OfferSignalReader
{
    /** @return array{site_id: string, status: string, created_at: string, updated_at: string}|null */
    public function findSignalOffer(string $id): ?array;
}
