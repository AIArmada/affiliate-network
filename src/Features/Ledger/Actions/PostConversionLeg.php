<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Contracts\ManagedProgramCommission;
use AIArmada\AffiliateNetwork\Contracts\ManagedPromotionCodes;
use AIArmada\AffiliateNetwork\Contracts\ManagedPromotionLinks;
use AIArmada\AffiliateNetwork\Contracts\NetworkLedger;
use AIArmada\AffiliateNetwork\Contracts\ProgramAttributionAuthority;
use AIArmada\AffiliateNetwork\Data\CommercialEventIdentity;
use AIArmada\AffiliateNetwork\Data\ExternalCommissionOutcome;
use AIArmada\AffiliateNetwork\Data\ExternalServiceSubject;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Data\RestrictionContext;
use AIArmada\AffiliateNetwork\Data\VerifiedExternalServiceEvidence;
use AIArmada\AffiliateNetwork\Data\VerifiedManagedEvent;
use AIArmada\AffiliateNetwork\Data\VerifiedManagedRedemption;
use AIArmada\AffiliateNetwork\Exceptions\AffiliatesNotInstalled;
use AIArmada\AffiliateNetwork\Exceptions\CommercialEventConflict;
use AIArmada\AffiliateNetwork\Exceptions\RestrictionViolatedException;
use AIArmada\AffiliateNetwork\Features\Attribution\Api\AttributionApi;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferRecord;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\EnrollmentApi;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\ResolveLocalOrderLeg;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\AffiliateNetwork\Platform\AffiliateProfileGuard;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class PostConversionLeg
{
    public function __construct(
        private readonly CatalogApi $catalog,
        private readonly SitesApi $sites,
        private readonly EnrollmentApi $enrollments,
        private readonly AffiliateProfileGuard $affiliateProfileGuard,
        private readonly ReserveConversionFunding $funding,
        private readonly ResolveManagedCommission $managed,
        private readonly AttributionApi $attribution,
    ) {}

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function execute(
        string $offerId,
        string $affiliateId,
        int $revenueMinor,
        ?string $currency,
        string $externalReference,
        string $eventType = 'purchase',
        LegStatus $status = LegStatus::Posted,
        ?string $linkId = null,
        ?string $couponCode = null,
        ?string $siteId = null,
        ?string $linkCode = null,
        ?string $subId = null,
        ?string $subId2 = null,
        ?string $subId3 = null,
        array $metadata = [],
        ?CarbonImmutable $occurredAt = null,
        ?string $country = null,
        ?string $channel = null,
        ?string $device = null,
        ?ExternalCommissionOutcome $externalCommission = null,
        ?VerifiedManagedRedemption $redemption = null,
        ?string $verifiedClickId = null,
        ?string $localOrderId = null,
        ?VerifiedManagedEvent $sourceEvidence = null,
    ): NetworkConversionLeg {
        return ($this->prepare(
            $offerId,
            $affiliateId,
            $revenueMinor,
            $currency,
            $externalReference,
            $eventType,
            $status,
            $linkId,
            $couponCode,
            $siteId,
            $linkCode,
            $subId,
            $subId2,
            $subId3,
            $metadata,
            $occurredAt,
            $country,
            $channel,
            $device,
            $externalCommission,
            $redemption,
            $verifiedClickId,
            $localOrderId,
            $sourceEvidence,
        ))();
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return Closure(): NetworkConversionLeg
     */
    public function prepare(
        string $offerId,
        string $affiliateId,
        int $revenueMinor,
        ?string $currency,
        string $externalReference,
        string $eventType = 'purchase',
        LegStatus $status = LegStatus::Posted,
        ?string $linkId = null,
        ?string $couponCode = null,
        ?string $siteId = null,
        ?string $linkCode = null,
        ?string $subId = null,
        ?string $subId2 = null,
        ?string $subId3 = null,
        array $metadata = [],
        ?CarbonImmutable $occurredAt = null,
        ?string $country = null,
        ?string $channel = null,
        ?string $device = null,
        ?ExternalCommissionOutcome $externalCommission = null,
        ?VerifiedManagedRedemption $redemption = null,
        ?string $verifiedClickId = null,
        ?string $localOrderId = null,
        ?VerifiedManagedEvent $sourceEvidence = null,
    ): Closure {
        $externalReference = mb_trim($externalReference);
        $eventType = mb_trim($eventType);

        if ($externalReference === '' || mb_strlen($externalReference) > 120 || $eventType === '' || mb_strlen($eventType) > 64) {
            throw new InvalidArgumentException('Conversion external reference and event type must be non-empty and within their length bounds.');
        }

        $proof = null;

        if (ExternalServiceSubject::applies($eventType) && $status !== LegStatus::Superseded) {
            $offer = $this->catalog->findOfferUnscoped($offerId);
            if ($offer !== null && $offer->managedProgramId === null) {
                $siteId ??= $offer->siteId;

                if ($offer->siteId !== $siteId) {
                    throw new InvalidArgumentException('Conversion site does not match the offer site.');
                }

                $this->affiliateProfileGuard->assertCanWriteFor($affiliateId);
                $externalCommission?->assertEvent($siteId, $externalReference, $eventType);

                if ($this->findByIdempotencyKey(CommercialEventIdentity::key($siteId, $externalReference, $eventType)) === null) {
                    $verification = app(VerifyExternalServiceOutcome::class);
                    $proof = $verification->acquire($verification->postSubject($siteId, $offerId, $affiliateId, $externalReference, $eventType, $revenueMinor, $currency, $externalCommission, $linkId, $couponCode, $occurredAt?->startOfSecond()));
                }
            }
        }

        return fn (): NetworkConversionLeg => $this->post(
            $proof,
            $offerId,
            $affiliateId,
            $revenueMinor,
            $currency,
            $externalReference,
            $eventType,
            $status,
            $linkId,
            $couponCode,
            $siteId,
            $linkCode,
            $subId,
            $subId2,
            $subId3,
            $metadata,
            $occurredAt,
            $country,
            $channel,
            $device,
            $externalCommission,
            $redemption,
            $verifiedClickId,
            $localOrderId,
            $sourceEvidence,
        );
    }

    /** @param array<string, mixed> $metadata */
    private function post(
        ?VerifiedExternalServiceEvidence $proof,
        string $offerId,
        string $affiliateId,
        int $revenueMinor,
        ?string $currency,
        string $externalReference,
        string $eventType = 'purchase',
        LegStatus $status = LegStatus::Posted,
        ?string $linkId = null,
        ?string $couponCode = null,
        ?string $siteId = null,
        ?string $linkCode = null,
        ?string $subId = null,
        ?string $subId2 = null,
        ?string $subId3 = null,
        array $metadata = [],
        ?CarbonImmutable $occurredAt = null,
        ?string $country = null,
        ?string $channel = null,
        ?string $device = null,
        ?ExternalCommissionOutcome $externalCommission = null,
        ?VerifiedManagedRedemption $redemption = null,
        ?string $verifiedClickId = null,
        ?string $localOrderId = null,
        ?VerifiedManagedEvent $sourceEvidence = null,
    ): NetworkConversionLeg {
        if ($sourceEvidence?->localOrderId !== null) {
            throw new CommercialEventConflict('A verified native order must use the local commission attribution pipeline.');
        }

        if ($localOrderId !== null && ($status !== LegStatus::Provisional || $verifiedClickId === null || $occurredAt === null)) {
            throw new InvalidArgumentException('Local checkout requires a provisional conversion with verified click and payment occurrence.');
        }

        $reportedOccurrence = $occurredAt?->startOfSecond();
        $siteId ??= $this->catalog->findOfferUnscoped($offerId)?->siteId;

        if ($siteId === null) {
            throw new InvalidArgumentException('A commercial conversion requires an existing merchant site.');
        }

        $externalCommission?->assertEvent($siteId, $externalReference, $eventType);

        $idempotencyKey = CommercialEventIdentity::key($siteId, $externalReference, $eventType);

        $this->affiliateProfileGuard->assertCanWriteFor($affiliateId);

        if ($sourceEvidence !== null) {
            app(ProgramAttributionAuthority::class)->assertManagedEventClaim($sourceEvidence);
        }

        $existing = $this->findByIdempotencyKey($idempotencyKey);

        if ($existing instanceof NetworkConversionLeg) {
            $this->assertReplayMatches($existing, $affiliateId, $offerId, $siteId, $eventType, $revenueMinor, $currency, $linkId, $couponCode, $reportedOccurrence, $externalCommission, $redemption, $verifiedClickId, $localOrderId, $sourceEvidence, $subId, $subId2, $subId3);

            return $existing;
        }

        $occurredAt = $reportedOccurrence ?? CarbonImmutable::now();
        $connection = (new NetworkConversionLeg)->getConnection();

        try {
            $leg = $connection->transaction(function () use ($affiliateId, $connection, $offerId, $idempotencyKey, $siteId, $revenueMinor, $currency, $externalReference, $eventType, $status, $linkId, $couponCode, $linkCode, $subId, $subId2, $subId3, $metadata, $occurredAt, $reportedOccurrence, $country, $channel, $device, $externalCommission, $redemption, $verifiedClickId, $localOrderId, $sourceEvidence, $proof): NetworkConversionLeg {
                $localOrder = $localOrderId === null ? null : app(ResolveLocalOrderLeg::class)->lockOrder($localOrderId, spl_object_id($connection));
                $this->affiliateProfileGuard->lockForWrite($affiliateId, spl_object_id($connection));
                $offer = $this->catalog->lockOfferUnscoped($offerId, spl_object_id($connection));

                if ($offer === null || $offer->siteId !== $siteId) {
                    throw new InvalidArgumentException('Conversion site does not match the offer site.');
                }

                $site = $this->sites->lockSiteUnscoped($siteId, spl_object_id($connection));

                if ($offer->payoutOperator === PayoutOperator::AffiliateLedger && ! app()->bound(NetworkLedger::class)) {
                    throw AffiliatesNotInstalled::forFeature('selected payout operator');
                }

                $existing = $this->findByIdempotencyKey($idempotencyKey);

                if ($existing instanceof NetworkConversionLeg) {
                    $this->assertReplayMatches($existing, $affiliateId, $offerId, $siteId, $eventType, $revenueMinor, $currency, $linkId, $couponCode, $reportedOccurrence, $externalCommission, $redemption, $verifiedClickId, $localOrderId, $sourceEvidence, $subId, $subId2, $subId3);

                    return $existing;
                }

                if ($offer->managedProgramId !== null && $sourceEvidence === null && $localOrder === null) {
                    throw new CommercialEventConflict('Managed conversion requires independently verified source evidence or an eligible native order.');
                }

                if ($localOrder !== null && ($offer->managedProgramId === null || $couponCode !== null || $redemption !== null)) {
                    throw new CommercialEventConflict('Native order conversion requires a managed link promotion.');
                }

                if ($sourceEvidence !== null) {
                    if ($offer->managedProgramId === null || $localOrderId !== null || $reportedOccurrence === null) {
                        throw new InvalidArgumentException('Source event evidence requires a remote managed conversion.');
                    }

                    $sourceEvidence->assertMatches($siteId, $externalReference, $eventType, $revenueMinor, $currency, $reportedOccurrence, $verifiedClickId, $redemption?->evidenceReference);

                    if (NetworkConversionLeg::query()->withoutGlobalScopes()->where('source_event_key', $sourceEvidence->key())->exists()) {
                        throw new InvalidArgumentException('Source event evidence has already been consumed.');
                    }
                }

                $grantId = null;

                if ($offer->managedProgramId !== null && ($status !== LegStatus::Superseded || $sourceEvidence !== null || $redemption !== null)) {
                    if ($site === null || ! $site->isVerified() || ! app()->bound(ManagedProgramCommission::class)) {
                        throw new InvalidArgumentException('Managed conversion requires a verified merchant and commission authority.');
                    }

                    $grantId = app(ManagedProgramCommission::class)->assertEligible($offer->managedProgramId, $site->ownerType, $site->ownerId, $affiliateId, $currency, $occurredAt, spl_object_id($connection), $siteId, $offerId, $offer->payoutOperator->value);

                    if ($grantId !== null && ($occurredAt->gt(CarbonImmutable::now()) || ! $this->enrollments->allowsPromotionUnscoped($offer, $affiliateId, spl_object_id($connection))
                        || ($sourceEvidence === null && $localOrderId === null)
                        || ($linkId !== null && $verifiedClickId === null)
                        || ($linkId === null && $redemption === null))) {
                        throw new InvalidArgumentException('Delegated conversion requires approved participation and verified event and promotion evidence.');
                    }
                }

                $canonicalTrackingLinkId = null;
                $verifiedTouch = null;

                if ($offer->managedProgramId !== null && $linkId !== null) {
                    $promotion = $this->attribution->findLinkByIdUnscoped($linkId);

                    if ($promotion === null || $promotion->offerId !== $offerId || $promotion->affiliateId !== $affiliateId
                        || $promotion->siteId !== $siteId || $promotion->canonicalTrackingLinkId === null) {
                        throw new InvalidArgumentException('Managed conversion requires a matching canonical promotion link.');
                    }

                    $canonicalTrackingLinkId = $promotion->canonicalTrackingLinkId;

                    if (($status !== LegStatus::Superseded || $sourceEvidence !== null || $grantId !== null) && (! app()->bound(ManagedPromotionLinks::class)
                        || ! app(ManagedPromotionLinks::class)->lockForConversion($canonicalTrackingLinkId, $affiliateId, $offer->managedProgramId, $grantId, spl_object_id($connection)))) {
                        throw new InvalidArgumentException('Managed conversion promotion does not match its issuing grant and program.');
                    }

                    if ($verifiedClickId !== null) {
                        $verifiedTouch = $this->attribution->verifiedManagedLinkTouch($promotion, $verifiedClickId);

                        $ttlMinutes = $offer->cookieDays !== null ? $offer->cookieDays * 1440 : (int) config('affiliate-network.cookies.ttl_minutes', 43200);

                        if ($verifiedTouch === null || $verifiedTouch->startOfSecond()->gt($occurredAt)
                            || ($ttlMinutes > 0 && $verifiedTouch->addMinutes($ttlMinutes)->lt($occurredAt))
                            || ! $this->catalog->wasOfferActiveAt($offerId, $verifiedTouch)) {
                            throw new InvalidArgumentException('Managed conversion click evidence is invalid.');
                        }
                    }
                } elseif ($verifiedClickId !== null) {
                    throw new InvalidArgumentException('Verified click evidence requires a managed promotion link.');
                }

                if ($localOrder !== null) {
                    app(ResolveLocalOrderLeg::class)->assertPosting($localOrder, $siteId, $offerId, $affiliateId, $linkCode, $verifiedClickId, $verifiedTouch, $externalReference, $eventType, $revenueMinor, $currency, $occurredAt);
                }

                $canonicalPromotionCodeId = null;

                if ($offer->managedProgramId !== null && $couponCode !== null) {
                    $coupon = $redemption === null ? null : $this->attribution->resolveCouponForSite($siteId, $couponCode, $redemption->redeemedAt);

                    if ($redemption === null || $coupon === null || $coupon->offerId !== $offerId || $coupon->affiliateId !== $affiliateId
                        || $coupon->canonicalPromotionCodeId === null
                        || ! $redemption->matches($coupon->canonicalPromotionCodeId, $siteId, $offer->managedProgramId, $affiliateId, $externalReference, $eventType, $revenueMinor, $currency, $occurredAt)) {
                        throw new InvalidArgumentException('Managed coupon conversion requires verified canonical redemption evidence.');
                    }

                    $canonicalPromotionCodeId = $coupon->canonicalPromotionCodeId;

                    if (NetworkConversionLeg::query()->withoutGlobalScopes()->where('redemption_evidence_key', $redemption->key())->exists()) {
                        throw new InvalidArgumentException('Promotion redemption evidence has already been consumed.');
                    }

                    app(ManagedPromotionCodes::class)->claimRedemption($redemption, spl_object_id($connection), $grantId);
                } elseif ($redemption !== null) {
                    throw new InvalidArgumentException('Redemption evidence requires a managed coupon conversion.');
                }

                if ($sourceEvidence !== null) {
                    $networkTouch = $verifiedTouch;

                    if ($redemption !== null && ($networkTouch === null || $redemption->redeemedAt->gt($networkTouch))) {
                        $networkTouch = $redemption->redeemedAt;
                    }

                    if ($networkTouch === null || ! app()->bound(ProgramAttributionAuthority::class)) {
                        throw new InvalidArgumentException('Verified managed events require canonical attribution authority and promotion evidence.');
                    }

                    $decision = app(ProgramAttributionAuthority::class)->decide($sourceEvidence->engineTouchAt, $networkTouch, null, null, true);
                    $expectedStatus = $decision['attribution_winner'] === 'engine' ? LegStatus::Superseded : LegStatus::Posted;

                    if ($status !== $expectedStatus) {
                        throw new InvalidArgumentException('Managed conversion status conflicts with the authoritative attribution decision.');
                    }

                    app(ProgramAttributionAuthority::class)->bindManagedDecision($sourceEvidence, $decision['attribution_winner'], spl_object_id($connection));

                    $metadata = array_merge($metadata, $decision);
                }

                $this->assertRestrictions($offer, $revenueMinor, $currency, $country, $channel, $device);

                $pricingCurrency = $this->pricingCurrency($offer, $site?->budgetCurrency);
                $resolvedCurrency = mb_strtoupper((string) ($currency ?? $pricingCurrency ?? config('affiliate-network.currency.default', 'MYR')));

                unset($metadata['local_attribution_evidence'], $metadata['source_event_evidence'], $metadata['source_correction_evidence'], $metadata['managed_commission_schedule'], $metadata['managed_pricing_facts_hash'], $metadata['managed_pricing_context'], $metadata['external_commission_outcome'], $metadata['external_service_evidence'], $metadata['fulfilled'], $metadata['unfulfillable'], $metadata['reconciliation_required'], $metadata['adjustment_reference'], $metadata['adjustment_reason'], $metadata['reverses_id'], $metadata['superseded_reason'], $metadata['attribution_policy_rejection']);

                if ($sourceEvidence !== null) {
                    $metadata['source_event_evidence'] = $sourceEvidence->toArray();
                }

                if ($offer->managedProgramId !== null && $externalCommission !== null) {
                    throw new InvalidArgumentException('Managed programs cannot accept externally supplied commission amounts.');
                }

                $externalService = null;
                if ($offer->managedProgramId === null && ExternalServiceSubject::applies($eventType) && $status !== LegStatus::Superseded) {
                    $verification = app(VerifyExternalServiceOutcome::class);
                    $externalService = $verification->accept(
                        $verification->postSubject($siteId, $offerId, $affiliateId, $externalReference, $eventType, $revenueMinor, $currency, $externalCommission, $linkId, $couponCode, $reportedOccurrence),
                        $proof,
                    );
                    $metadata['external_service_evidence'] = $externalService->audit();
                }

                $tierRateBp = $tierMinVolume = null;
                $agreementTerms = null;

                if ($status === LegStatus::Superseded) {
                    $commission = $feeBp = $fee = $payout = 0;
                    $tierRateBp = $tierMinVolume = null;
                } elseif ($offer->managedProgramId !== null) {
                    if ($site === null) {
                        throw new InvalidArgumentException('Managed conversion requires a merchant site.');
                    }

                    $pricingFacts = $localOrder !== null ? app(ResolveLocalOrderLeg::class)->pricingFacts($localOrder) : null;

                    $allocation = $this->managed->execute(
                        $offer,
                        $site,
                        $affiliateId,
                        max(0, $revenueMinor),
                        $resolvedCurrency,
                        $eventType,
                        $occurredAt,
                        in_array($status, [LegStatus::Pending, LegStatus::Posted], true),
                        spl_object_id($connection),
                        $pricingFacts,
                    );
                    if ($allocation['grantId'] !== $grantId) {
                        throw new InvalidArgumentException('Conversion participation changed during acceptance.');
                    }

                    $commission = $allocation['commission'];
                    $feeBp = $allocation['feeBp'];
                    $fee = $allocation['fee'];
                    $payout = $allocation['payout'];
                    $metadata['managed_commission_schedule'] = $allocation['schedule'];

                    if ($pricingFacts !== null) {
                        $metadata['managed_pricing_facts_hash'] = app(ResolveLocalOrderLeg::class)->pricingFactsHash($pricingFacts);
                    }

                    $metadata['commercial_agreement'] = $allocation['agreement'];
                    $tierRateBp = $tierMinVolume = null;
                } else {
                    if ($externalCommission === null && $status !== LegStatus::Provisional) {
                        throw new InvalidArgumentException('External programs require an authoritative commission outcome.');
                    }

                    if ($externalCommission !== null) {
                        if ($pricingCurrency !== null && $externalCommission->currency !== mb_strtoupper($pricingCurrency)) {
                            throw new InvalidArgumentException('External commission currency must match the agreed commercial currency.');
                        }

                        $resolvedCurrency = $externalCommission->currency;
                        $metadata['external_commission_outcome'] = $externalCommission->toArray();
                    }

                    $commission = $externalCommission->commissionMinor ?? 0;
                    $agreementTerms = $this->enrollments->lockedAgreementForAcceptance($offerId, $affiliateId, $occurredAt, spl_object_id($connection));
                    $agreementFeeBp = $agreementTerms !== null ? $agreementTerms->networkFeeBp : null;
                    $feeBp = max(0, min(10000, $agreementFeeBp ?? $offer->networkFeeBp ?? (int) config('affiliate-network.fees.default_bp', 0)));
                    $fee = min($commission, (int) round($commission * $feeBp / 10000));
                    $payout = $commission - $fee;
                    $metadata['commercial_agreement'] = $agreementTerms?->toSnapshot();
                }

                if ($commission > 0 && $site?->budgetCurrency !== null && mb_strtoupper($site->budgetCurrency) !== $resolvedCurrency) {
                    throw new InvalidArgumentException('Commission currency does not match merchant funding currency.');
                }

                [$effectiveStatus, $locksAt, $lockedAt] = $this->lockingWindow($status, $offer, $site?->defaultLockingDays, $occurredAt);

                $attributes = [
                    'link_id' => $linkId,
                    'canonical_tracking_link_id' => $canonicalTrackingLinkId,
                    'verified_click_id' => $verifiedClickId,
                    'local_order_id' => $localOrderId,
                    'source_event_key' => $sourceEvidence?->key(),
                    'external_service_evidence_key' => $externalService?->key(),
                    'verified_clicked_at' => $verifiedTouch,
                    'canonical_promotion_code_id' => $canonicalPromotionCodeId,
                    'redemption_evidence_key' => $redemption?->key(),
                    'redemption_reference' => $redemption?->evidenceReference,
                    'offer_id' => $offerId,
                    'managed_program_id' => $offer->managedProgramId,
                    'participation_grant_id' => $grantId,
                    'participation_accepted_at' => $grantId !== null && in_array($effectiveStatus, [LegStatus::Pending, LegStatus::Posted], true) ? CarbonImmutable::now() : null,
                    'payout_operator' => $offer->payoutOperator,
                    'agreement_id' => $this->agreementId($metadata),
                    'agreement_version' => $this->agreementVersion($metadata),
                    'settlement_responsibility' => $this->settlementResponsibility($metadata),
                    'payment_terms_days' => $this->paymentTermsDays($metadata),
                    'site_id' => $siteId,
                    'affiliate_id' => $affiliateId,
                    'link_code' => $linkCode,
                    'idempotency_key' => $idempotencyKey,
                    'revenue_minor' => max(0, $revenueMinor),
                    'revenue_currency' => $currency !== null ? mb_strtoupper($currency) : null,
                    'commission_minor' => $commission,
                    'commission_currency' => $resolvedCurrency,
                    'fee_minor' => $fee,
                    'fee_bp' => $feeBp,
                    'payout_minor' => $payout,
                    'tier_rate_bp' => $tierRateBp,
                    'tier_min_volume_minor' => $tierMinVolume,
                    'external_reference' => $externalReference,
                    'event_type' => $eventType,
                    'status' => $effectiveStatus,
                    'coupon_code' => $couponCode,
                    'sub_id' => $subId,
                    'sub_id_2' => $subId2,
                    'sub_id_3' => $subId3,
                    'metadata' => $metadata === [] ? null : $metadata,
                    'locks_at' => $locksAt,
                    'locked_at' => $lockedAt,
                    'occurred_at' => $occurredAt,
                ];

                $legId = (string) Str::uuid7();

                if (in_array($effectiveStatus, [LegStatus::Pending, LegStatus::Posted], true)) {
                    $this->funding->execute($offerId, $affiliateId, $siteId, $commission, $payout, $resolvedCurrency, $occurredAt, spl_object_id($connection), $legId);
                }

                $created = new NetworkConversionLeg($attributes);
                $created->id = $legId;

                if (! $created->save()) {
                    throw new RuntimeException('Conversion acceptance was cancelled.');
                }

                return $created;
            }, attempts: 1);
        } catch (QueryException $exception) {
            if (! self::isUniqueViolation($exception)) {
                throw $exception;
            }

            $existing = $this->findByIdempotencyKey($idempotencyKey);

            if (! $existing instanceof NetworkConversionLeg) {
                if ($redemption !== null && NetworkConversionLeg::query()->withoutGlobalScopes()->where('redemption_evidence_key', $redemption->key())->exists()) {
                    throw new InvalidArgumentException('Promotion redemption evidence has already been consumed.', previous: $exception);
                }

                if ($sourceEvidence !== null && NetworkConversionLeg::query()->withoutGlobalScopes()->where('source_event_key', $sourceEvidence->key())->exists()) {
                    throw new InvalidArgumentException('Source event evidence has already been consumed.', previous: $exception);
                }

                if ($localOrderId !== null && NetworkConversionLeg::query()->withoutGlobalScopes()->where('local_order_id', $localOrderId)->exists()) {
                    throw new CommercialEventConflict('Local order is already bound to a different commercial conversion.', previous: $exception);
                }

                throw $exception;
            }

            $this->assertReplayMatches($existing, $affiliateId, $offerId, $siteId, $eventType, $revenueMinor, $currency, $linkId, $couponCode, $reportedOccurrence, $externalCommission, $redemption, $verifiedClickId, $localOrderId, $sourceEvidence, $subId, $subId2, $subId3);

            return $existing;
        }

        return $leg;
    }

    /** @param array<string, mixed> $metadata */
    private function agreementId(array $metadata): ?string
    {
        $agreement = $metadata['commercial_agreement'] ?? null;

        return is_array($agreement) && is_string($agreement['id'] ?? null) ? $agreement['id'] : null;
    }

    /** @param array<string, mixed> $metadata */
    private function agreementVersion(array $metadata): ?int
    {
        $agreement = $metadata['commercial_agreement'] ?? null;

        return is_array($agreement) && is_int($agreement['version'] ?? null) ? $agreement['version'] : null;
    }

    /** @param array<string, mixed> $metadata */
    private function settlementResponsibility(array $metadata): ?string
    {
        $agreement = $metadata['commercial_agreement'] ?? null;

        return is_array($agreement) && is_string($agreement['settlement_responsibility'] ?? null) ? $agreement['settlement_responsibility'] : null;
    }

    /** @param array<string, mixed> $metadata */
    private function paymentTermsDays(array $metadata): int
    {
        $agreement = $metadata['commercial_agreement'] ?? null;

        return is_array($agreement) && is_int($agreement['payment_terms_days'] ?? null) ? $agreement['payment_terms_days'] : 0;
    }

    private function assertReplayMatches(NetworkConversionLeg $existing, string $affiliateId, string $offerId, ?string $siteId, string $eventType, int $revenueMinor, ?string $currency, ?string $linkId, ?string $couponCode, ?CarbonImmutable $reportedOccurrence, ?ExternalCommissionOutcome $externalCommission, ?VerifiedManagedRedemption $redemption, ?string $verifiedClickId, ?string $localOrderId, ?VerifiedManagedEvent $sourceEvidence, ?string $subId, ?string $subId2, ?string $subId3): void
    {
        if ($existing->affiliate_id !== $affiliateId
            || $existing->offer_id !== $offerId
            || $existing->site_id !== $siteId
            || $existing->event_type !== $eventType
            || $existing->sub_id !== $subId
            || $existing->sub_id_2 !== $subId2
            || $existing->sub_id_3 !== $subId3
            || $existing->link_id !== $linkId
            || $existing->verified_click_id !== $verifiedClickId
            || $existing->local_order_id !== $localOrderId
            || $existing->source_event_key !== $sourceEvidence?->key()
            || ($sourceEvidence !== null && ! $sourceEvidence->matchesRecorded($existing->metadata['source_event_evidence'] ?? null))
            || ($reportedOccurrence !== null && ! $existing->occurred_at->equalTo($reportedOccurrence))
            || $existing->coupon_code !== $couponCode
            || $existing->redemption_evidence_key !== $redemption?->key()
            || $existing->redemption_reference !== $redemption?->evidenceReference
            || ($redemption !== null && ($existing->canonical_promotion_code_id === null || $existing->managed_program_id === null || $siteId === null
                || ! $redemption->matches($existing->canonical_promotion_code_id, $siteId, $existing->managed_program_id, $affiliateId, $existing->external_reference, $eventType, $revenueMinor, $currency, $existing->occurred_at)))
            || ($existing->status !== LegStatus::Superseded && ! ExternalCommissionOutcome::matchesRecorded($existing->metadata['external_commission_outcome'] ?? null, $externalCommission))
            || $existing->revenue_minor !== max(0, $revenueMinor)
            || $existing->revenue_currency !== ($currency === null ? null : mb_strtoupper($currency))) {
            throw new CommercialEventConflict('Conversion idempotency key is already bound to different terms.');
        }
    }

    public function findByIdempotencyKey(string $idempotencyKey): ?NetworkConversionLeg
    {
        return NetworkConversionLeg::query()
            ->withoutGlobalScopes()
            ->where('idempotency_key', $idempotencyKey)
            ->first();
    }

    private function assertRestrictions(
        OfferRecord $offer,
        int $revenueMinor,
        ?string $currency,
        ?string $country,
        ?string $channel,
        ?string $device,
    ): void {
        $reason = $this->catalog->evaluateRestrictions($offer, new RestrictionContext(
            country: $country,
            channel: $channel,
            device: $device,
            orderMinor: max(0, $revenueMinor),
            currency: $currency,
        ));

        if ($reason !== null) {
            throw RestrictionViolatedException::forOffer($offer->id, $reason);
        }
    }

    /**
     * @return array{LegStatus, CarbonImmutable|null, CarbonImmutable|null}
     */
    private function lockingWindow(
        LegStatus $status,
        ?OfferRecord $offer,
        ?int $siteDefaultDays,
        CarbonImmutable $occurredAt,
    ): array {
        if ($status !== LegStatus::Posted) {
            return [$status, null, null];
        }

        $lockingDays = $this->effectiveLockingDays($offer, $siteDefaultDays);

        if ($lockingDays > 0) {
            return [LegStatus::Pending, $occurredAt->addDays($lockingDays), null];
        }

        return [LegStatus::Posted, null, $occurredAt];
    }

    private function effectiveLockingDays(?OfferRecord $offer, ?int $siteDefaultDays): int
    {
        if ($offer !== null && $offer->lockingDays > 0) {
            return $offer->lockingDays;
        }

        if ($siteDefaultDays !== null && $siteDefaultDays > 0) {
            return $siteDefaultDays;
        }

        return max(0, (int) config('affiliate-network.locking.default_days', 0));
    }

    private function pricingCurrency(?OfferRecord $offer, ?string $budgetCurrency): ?string
    {
        if ($offer !== null && $offer->currency !== null && $offer->currency !== '') {
            return $offer->currency;
        }

        return $budgetCurrency;
    }

    private static function isUniqueViolation(QueryException $exception): bool
    {
        return (string) ($exception->errorInfo[0] ?? $exception->getCode()) === '23505';
    }
}
