<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Contracts\ExternalServiceEvidenceVerifier;
use AIArmada\AffiliateNetwork\Data\ExternalCommissionOutcome;
use AIArmada\AffiliateNetwork\Data\ExternalServiceSubject;
use AIArmada\AffiliateNetwork\Data\VerifiedExternalServiceEvidence;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\CommerceSupport\Support\ExternalCallBoundary;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

final class VerifyExternalServiceOutcome
{
    public function acquire(ExternalServiceSubject $subject): VerifiedExternalServiceEvidence
    {
        if (! ExternalCallBoundary::isOpen((new NetworkConversionLeg)->getConnection())) {
            throw new InvalidArgumentException('External service evidence verification requires an outermost committed transaction boundary.');
        }

        $proof = app()->bound(ExternalServiceEvidenceVerifier::class)
            ? app(ExternalServiceEvidenceVerifier::class)->verify($subject)
            : null;

        if ($proof === null || ! $proof->matches($subject)) {
            throw new InvalidArgumentException('External paid service requires independent payment and eligibility evidence matching the commercial obligation.');
        }

        return $proof;
    }

    public function accept(ExternalServiceSubject $subject, ?VerifiedExternalServiceEvidence $proof): VerifiedExternalServiceEvidence
    {
        if ($proof === null || ! $proof->matches($subject)) {
            throw new InvalidArgumentException('Independent external service evidence no longer matches the locked commercial obligation.');
        }

        if (NetworkConversionLeg::query()->withoutGlobalScopes()->where('external_service_evidence_key', $proof->key())->exists()) {
            throw new InvalidArgumentException('External service evidence has already been allocated.');
        }

        return $proof;
    }

    public function postSubject(string $siteId, string $offerId, string $affiliateId, string $externalReference, string $eventType, int $revenueMinor, ?string $currency, ?ExternalCommissionOutcome $commission, ?string $linkId, ?string $couponCode, ?CarbonImmutable $occurredAt): ExternalServiceSubject
    {
        if ($commission === null || $occurredAt === null || $revenueMinor <= 0 || $currency === null
            || preg_match('/^[A-Z]{3}$/D', mb_strtoupper($currency)) !== 1 || $occurredAt->isFuture()) {
            throw new InvalidArgumentException('External paid service requires independently verified paid revenue and commission terms.');
        }

        return new ExternalServiceSubject(
            'post',
            $siteId,
            $offerId,
            $affiliateId,
            $externalReference,
            $eventType,
            $externalReference,
            0,
            $revenueMinor,
            mb_strtoupper($currency),
            0,
            $commission->commissionMinor,
            $commission->currency,
            $commission->evidenceReference,
            $linkId,
            $couponCode,
            $occurredAt,
        );
    }

    public function correctionSubject(NetworkConversionLeg $root, string $operation, string $reference, int $previousRevenue, int $newRevenue, int $previousCommission, int $newCommission, ?string $evidenceReference): ?ExternalServiceSubject
    {
        if ($root->managed_program_id !== null || ! ExternalServiceSubject::applies($root->event_type)) {
            return null;
        }

        return new ExternalServiceSubject(
            $operation,
            $root->site_id ?? throw new InvalidArgumentException('Service correction requires a merchant site.'),
            $root->offer_id,
            $root->affiliate_id,
            $root->external_reference,
            $root->event_type,
            $reference,
            $previousRevenue,
            $newRevenue,
            $root->revenue_currency ?? throw new InvalidArgumentException('Service correction requires revenue currency.'),
            $previousCommission,
            $newCommission,
            $root->commission_currency,
            $evidenceReference,
            $root->link_id,
            $root->coupon_code,
            $root->occurred_at,
            $root->external_service_evidence_key ?? throw new InvalidArgumentException('Service correction requires original independent evidence.'),
        );
    }
}
