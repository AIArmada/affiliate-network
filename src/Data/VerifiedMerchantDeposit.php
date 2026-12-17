<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Data;

use Carbon\CarbonImmutable;

final readonly class VerifiedMerchantDeposit
{
    public function __construct(
        public string $siteId,
        public string $provider,
        public string $transactionId,
        public string $reference,
        public int $amountMinor,
        public string $currency,
        public CarbonImmutable $confirmedAt,
    ) {}

    public function key(): string
    {
        return hash('sha256', json_encode([$this->provider, $this->transactionId, $this->siteId], JSON_THROW_ON_ERROR));
    }
}
