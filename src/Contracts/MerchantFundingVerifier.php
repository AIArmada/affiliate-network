<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Contracts;

use AIArmada\AffiliateNetwork\Data\VerifiedMerchantDeposit;

interface MerchantFundingVerifier
{
    public function verify(string $siteId, string $reference): ?VerifiedMerchantDeposit;
}
