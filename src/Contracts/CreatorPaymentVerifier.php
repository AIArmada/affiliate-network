<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Contracts;

use AIArmada\AffiliateNetwork\Data\NetworkLegSnapshot;
use AIArmada\AffiliateNetwork\Data\VerifiedCreatorPayment;

interface CreatorPaymentVerifier
{
    public function verify(NetworkLegSnapshot $leg, string $reference): ?VerifiedCreatorPayment;
}
