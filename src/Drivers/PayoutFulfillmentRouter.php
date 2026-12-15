<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers;

use AIArmada\AffiliateNetwork\Contracts\Fulfillment;
use AIArmada\AffiliateNetwork\Contracts\NetworkLedger;
use AIArmada\AffiliateNetwork\Data\FulfillmentResult;
use AIArmada\AffiliateNetwork\Data\NetworkLegSnapshot;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Drivers\Affiliates\AffiliateLedgerFulfillmentDriver;
use AIArmada\AffiliateNetwork\Exceptions\AffiliatesNotInstalled;

final readonly class PayoutFulfillmentRouter implements Fulfillment
{
    public function __construct(private HostManualFulfillmentDriver $manual, private ?NetworkLedger $ledger = null) {}

    public function fulfillsAutomatically(PayoutOperator $operator): bool
    {
        return $this->driver($operator)->fulfillsAutomatically($operator);
    }

    public function fulfill(NetworkLegSnapshot $leg, ?string $reference = null): FulfillmentResult
    {
        return $this->driver($leg->payoutOperator)->fulfill($leg, $reference);
    }

    private function driver(PayoutOperator $operator): Fulfillment
    {
        return match ($operator) {
            PayoutOperator::HostManual => $this->manual,
            PayoutOperator::AffiliateLedger => new AffiliateLedgerFulfillmentDriver(
                $this->ledger ?? throw AffiliatesNotInstalled::forFeature('selected payout operator'),
            ),
        };
    }
}
