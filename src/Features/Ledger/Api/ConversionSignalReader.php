<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Api;

interface ConversionSignalReader
{
    /** @return array{offer_id: string, affiliate_id: string, site_id: string|null, status: string, occurred_at: string}|null */
    public function findSignalConversion(string $id): ?array;
}
