<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Api;

interface MerchantReceivables
{
    /**
     * @return array{unbilled: array<string, array{site_id: string, currency: string, legs: int, commission_minor: int, fee_minor: int, payout_minor: int}>, outstanding: array<string, array{site_id: string, currency: string, statements: int, commission_minor: int, fee_minor: int, payout_minor: int, received_minor: int, credit_applied_minor: int, available_credit_minor: int, outstanding_minor: int}>}
     */
    public function execute(): array;
}
