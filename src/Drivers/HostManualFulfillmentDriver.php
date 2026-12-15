<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers;

use AIArmada\AffiliateNetwork\Contracts\Fulfillment;
use AIArmada\AffiliateNetwork\Data\FulfillmentReceipt;
use AIArmada\AffiliateNetwork\Data\FulfillmentResult;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\NetworkLegSnapshot;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use RuntimeException;

final class HostManualFulfillmentDriver implements Fulfillment
{
    public function fulfillsAutomatically(PayoutOperator $operator): bool
    {
        return false;
    }

    public function fulfill(NetworkLegSnapshot $leg, ?string $reference = null): FulfillmentResult
    {
        if ($leg->payoutOperator !== PayoutOperator::HostManual) {
            throw new InvalidArgumentException('Conversion does not select host-manual fulfillment.');
        }

        if ($leg->status !== LegStatus::Posted) {
            throw new RuntimeException('Only posted legs can be fulfilled.');
        }

        $existing = $leg->metadata['fulfilled'] ?? null;

        if ($leg->fulfilledAt !== null) {
            if (! is_array($existing) || ($existing['adapter'] ?? null) !== 'host-manual'
                || ! is_string($existing['reference'] ?? null) || mb_trim($existing['reference']) === '') {
                throw new RuntimeException('Persisted fulfillment receipt does not match its selected adapter.');
            }

            return new FulfillmentResult(receipt: new FulfillmentReceipt(
                legId: $leg->id,
                adapter: 'host-manual',
                reference: $existing['reference'],
                fulfilledAt: $leg->fulfilledAt,
            ));
        }

        if (! is_string($reference) || mb_trim($reference) === '') {
            throw new InvalidArgumentException('Host fulfillment requires a non-empty payout reference.');
        }

        return new FulfillmentResult(receipt: new FulfillmentReceipt(
            legId: $leg->id,
            adapter: 'host-manual',
            reference: mb_trim($reference),
            fulfilledAt: CarbonImmutable::now(),
        ));
    }
}
