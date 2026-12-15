<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers\Affiliates;

use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Features\Ledger\Api\LedgerApi;
use AIArmada\AffiliateNetwork\Platform\LedgerSourceRef;
use AIArmada\Affiliates\Data\ExternalConversion;
use AIArmada\Affiliates\Features\Conversions\Api\AcceptedExternalConversionAuthorization;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReference;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationScope;
use InvalidArgumentException;

final readonly class AffiliateAcceptedExternalConversionAuthorization implements AcceptedExternalConversionAuthorization
{
    public function __construct(private LedgerApi $ledger, private ProgramParticipationReader $participation) {}

    public function requiresAcceptedLeg(string $source): bool
    {
        return $source === AffiliatesLedgerDriver::SOURCE;
    }

    public function assertAccepted(ExternalConversion $draft, AffiliateLifecycleReference $affiliate, int $connectionIdentity): void
    {
        if (! $this->requiresAcceptedLeg($draft->source) || $draft->acceptedLegId === null) {
            throw new InvalidArgumentException('Network external posting requires an accepted commercial obligation.');
        }

        $leg = $this->ledger->lockAcceptedCommercialLeg($draft->acceptedLegId, $connectionIdentity);

        if ($leg === null || $leg->participationGrantId !== $draft->participationGrantId || ($draft->participationGrantId !== null && $leg->participationAcceptedAt === null)
            || $leg->payoutOperator !== PayoutOperator::AffiliateLedger || $leg->affiliateId !== $affiliate->id
            || $leg->affiliateId !== $draft->affiliateId || $leg->managedProgramId !== $draft->programId
            || $leg->siteId !== $draft->sourceScope || $leg->externalReference !== $draft->externalReference
            || $leg->eventType !== $draft->eventType || $leg->revenueMinor !== $draft->revenueMinor
            || $leg->payoutMinor !== $draft->commissionMinor || $leg->commissionCurrency !== $draft->currency
            || $leg->canonicalTrackingLinkId !== $draft->affiliateLinkId || $leg->canonicalPromotionCodeId !== $draft->affiliatePromotionCodeId
            || $leg->occurredAt === null || ! $leg->occurredAt->equalTo($draft->occurredAt->startOfSecond())
            || ($draft->metadata['offer_id'] ?? null) !== $leg->offerId || ($draft->metadata['site_id'] ?? null) !== $leg->siteId
            || ($draft->metadata['gross_commission_minor'] ?? null) !== $leg->commissionMinor || ($draft->metadata['network_fee_minor'] ?? null) !== $leg->feeMinor
            || LedgerSourceRef::forLeg($leg->linkId, $leg->couponCode, $leg->offerId, $leg->siteId) !== $draft->sourceRef) {
            throw new InvalidArgumentException('External posting does not match its accepted commercial obligation.');
        }

        if ($draft->participationGrantId !== null) {
            $this->participation->assertAccepted($draft->participationGrantId, $affiliate, $draft->programId ?? throw new InvalidArgumentException('Delegated posting requires a managed program.'), new ProgramParticipationScope($draft->sourceScope, $leg->offerId, $leg->payoutOperator->value), $leg->occurredAt, $leg->participationAcceptedAt, $connectionIdentity);
        }
    }

    public function assertReversal(string $legId, string $affiliateId, int $connectionIdentity): void
    {
        if ($this->ledger->lockCommercialCorrection($legId, $affiliateId, null, $connectionIdentity) === null) {
            throw new InvalidArgumentException('Network reversal requires an accepted commercial correction.');
        }
    }

    public function assertAdjustment(string $legId, string $affiliateId, string $adjustmentReference, int $deltaRevenueMinor, int $deltaCommissionMinor, int $connectionIdentity): void
    {
        $correction = $this->ledger->lockCommercialCorrection($legId, $affiliateId, $adjustmentReference, $connectionIdentity);

        if ($correction === null || $correction->revenueMinor !== $deltaRevenueMinor || $correction->payoutMinor !== $deltaCommissionMinor) {
            throw new InvalidArgumentException('Network adjustment requires an accepted commercial correction.');
        }
    }
}
