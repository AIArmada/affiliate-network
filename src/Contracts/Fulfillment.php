<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Contracts;

use AIArmada\AffiliateNetwork\Data\FulfillmentResult;
use AIArmada\AffiliateNetwork\Data\NetworkLegSnapshot;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;

interface Fulfillment
{
    public function fulfillsAutomatically(PayoutOperator $operator): bool;

    public function fulfill(NetworkLegSnapshot $leg, ?string $reference = null): FulfillmentResult;
}
