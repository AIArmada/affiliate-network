<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Contracts;

use AIArmada\AffiliateNetwork\Data\MerchantStatementSummary;
use AIArmada\AffiliateNetwork\Data\VerifiedMerchantPayment;

interface MerchantPaymentVerifier
{
    public function verify(MerchantStatementSummary $statement, string $reference): ?VerifiedMerchantPayment;
}
