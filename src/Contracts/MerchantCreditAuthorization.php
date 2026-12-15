<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Contracts;

use AIArmada\AffiliateNetwork\Data\MerchantStatementSummary;

interface MerchantCreditAuthorization
{
    public function authorize(MerchantStatementSummary $credit, MerchantStatementSummary $statement, int $amountMinor, string $reference): bool;
}
