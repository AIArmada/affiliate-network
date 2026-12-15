<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers\Affiliates;

use AIArmada\AffiliateNetwork\Contracts\Fulfillment;
use AIArmada\AffiliateNetwork\Contracts\NetworkLedger;
use AIArmada\AffiliateNetwork\Data\FulfillmentReceipt;
use AIArmada\AffiliateNetwork\Data\FulfillmentResult;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\NetworkConversionDraft;
use AIArmada\AffiliateNetwork\Data\NetworkLegSnapshot;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Platform\LedgerSourceRef;
use Carbon\CarbonImmutable;
use RuntimeException;

final class AffiliateLedgerFulfillmentDriver implements Fulfillment
{
    public function __construct(
        private readonly NetworkLedger $ledger,
    ) {}

    public function fulfillsAutomatically(PayoutOperator $operator): bool
    {
        return $operator === PayoutOperator::AffiliateLedger;
    }

    public function fulfill(NetworkLegSnapshot $leg, ?string $reference = null): FulfillmentResult
    {
        if ($leg->payoutOperator !== PayoutOperator::AffiliateLedger) {
            throw new RuntimeException('Conversion does not select Affiliate ledger fulfillment.');
        }

        if ($leg->status !== LegStatus::Posted) {
            throw new RuntimeException('Only posted legs can be fulfilled.');
        }

        $existing = $leg->metadata['fulfilled'] ?? null;

        if ($leg->fulfilledAt !== null) {
            if (! is_array($existing) || ($existing['adapter'] ?? null) !== 'affiliate-ledger'
                || ! is_string($existing['reference'] ?? null) || mb_trim($existing['reference']) === '') {
                throw new RuntimeException('Persisted fulfillment receipt does not match its selected adapter.');
            }

            return new FulfillmentResult(receipt: new FulfillmentReceipt(
                legId: $leg->id,
                adapter: 'affiliate-ledger',
                reference: $existing['reference'],
                fulfilledAt: $leg->fulfilledAt,
            ));
        }

        $posted = $this->ledger->post(new NetworkConversionDraft(
            trackingRef: LedgerSourceRef::forLeg($leg->linkId, $leg->couponCode, $leg->offerId, $leg->siteId),
            offerId: $leg->offerId,
            siteId: $leg->siteId ?? throw new RuntimeException('A commercial event requires a merchant site.'),
            affiliateId: $leg->affiliateId,
            linkCode: $leg->linkCode ?? 'coupon:' . ($leg->couponCode ?? ''),
            revenueMinor: $leg->revenueMinor,
            currency: $leg->commissionCurrency,
            externalReference: $leg->externalReference,
            commissionMinor: $leg->payoutMinor,
            occurredAt: $leg->occurredAt ?? throw new RuntimeException('A commercial event requires an occurrence time.'),
            eventType: $leg->eventType,
            managedProgramId: $leg->managedProgramId,
            canonicalTrackingLinkId: $leg->canonicalTrackingLinkId,
            canonicalPromotionCodeId: $leg->canonicalPromotionCodeId,
            participationGrantId: $leg->participationGrantId,
            acceptedLegId: $leg->id,
            metadata: [
                'gross_commission_minor' => $leg->commissionMinor,
                'network_fee_minor' => $leg->feeMinor,
                'network_fee_bp' => $leg->feeBp,
                'tier_rate_bp' => $leg->tierRateBp,
            ],
        ));

        if ($posted === null) {
            return new FulfillmentResult(unfulfillableReason: 'merchant_not_found');
        }

        if (self::isRejected($posted->status)) {
            return new FulfillmentResult(unfulfillableReason: 'merchant_rejected');
        }

        if ($posted->commissionMinor !== $leg->payoutMinor) {
            return new FulfillmentResult(unfulfillableReason: 'commission_mismatch');
        }

        if (mb_strtoupper($posted->commissionCurrency) !== mb_strtoupper($leg->commissionCurrency)) {
            return new FulfillmentResult(unfulfillableReason: 'currency_mismatch');
        }

        return new FulfillmentResult(receipt: new FulfillmentReceipt(
            legId: $leg->id,
            adapter: 'affiliate-ledger',
            reference: $posted->id,
            fulfilledAt: CarbonImmutable::now(),
        ));
    }

    private static function isRejected(string $status): bool
    {
        $normalized = mb_strtolower(basename(str_replace('\\', '/', $status)));

        return in_array($normalized, ['rejected', 'rejectedconversion'], true);
    }
}
