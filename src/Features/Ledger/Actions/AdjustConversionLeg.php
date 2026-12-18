<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Contracts\ManagedProgramCommission;
use AIArmada\AffiliateNetwork\Contracts\ProgramAttributionAuthority;
use AIArmada\AffiliateNetwork\Data\ExternalServiceSubject;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\PostbackEventType;
use AIArmada\AffiliateNetwork\Data\VerifiedManagedCorrection;
use AIArmada\AffiliateNetwork\Events\ConversionAdjusted;
use AIArmada\AffiliateNetwork\Exceptions\AffiliatesNotInstalled;
use AIArmada\AffiliateNetwork\Features\Attribution\Api\AttributionApi;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\ResolveLegOwnerQuery;
use AIArmada\AffiliateNetwork\Features\Postbacks\Api\PostbacksApi;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class AdjustConversionLeg
{
    public function __construct(
        private readonly ReserveConversionFunding $funding,
        private readonly AttributionApi $attribution,
        private readonly ResolveLegOwnerQuery $owners,
        private readonly PropagateLedgerAdjustment $propagation,
        private readonly ?PostbacksApi $postbacks = null,
    ) {}

    public function execute(
        string $legId,
        string $adjustmentReference,
        ?int $deltaRevenueMinor,
        string $reason,
        ?int $newRevenueMinor = null,
        ?int $newCommissionMinor = null,
        ?string $commissionEvidenceReference = null,
        ?VerifiedManagedCorrection $sourceCorrection = null,
        bool $remote = false,
        ?string $authorizedSiteId = null,
    ): NetworkConversionLeg {
        $adjustmentReference = mb_trim($adjustmentReference);

        if ($adjustmentReference === '' || mb_strlen($adjustmentReference) > 120) {
            throw new InvalidArgumentException('Adjustments require a non-empty adjustment reference.');
        }

        if (($deltaRevenueMinor === null) === ($newRevenueMinor === null)) {
            throw new InvalidArgumentException('Provide exactly one revenue delta or new revenue amount.');
        }

        $commissionEvidenceReference = $commissionEvidenceReference === null ? null : mb_trim($commissionEvidenceReference);

        $preview = NetworkConversionLeg::query()
            ->withoutGlobalScopes()
            ->whereKey($legId)
            ->firstOrFail();

        $owner = $this->owners->forLeg($preview);

        return OwnerContext::withOwner($owner, fn (): NetworkConversionLeg => $this->adjust(
            $preview,
            $legId,
            $adjustmentReference,
            $deltaRevenueMinor,
            $reason,
            $newRevenueMinor,
            $newCommissionMinor,
            $commissionEvidenceReference,
            $sourceCorrection,
            $remote,
            $authorizedSiteId,
        ));
    }

    private function adjust(
        NetworkConversionLeg $preview,
        string $legId,
        string $adjustmentReference,
        ?int $deltaRevenueMinor,
        string $reason,
        ?int $newRevenueMinor,
        ?int $newCommissionMinor,
        ?string $commissionEvidenceReference,
        ?VerifiedManagedCorrection $sourceCorrection,
        bool $remote,
        ?string $authorizedSiteId,
    ): NetworkConversionLeg {
        $verification = app(VerifyExternalServiceOutcome::class);
        $proof = null;
        if ($preview->managed_program_id === null && ExternalServiceSubject::applies($preview->event_type)) {
            if ($authorizedSiteId !== null && $preview->site_id !== $authorizedSiteId) {
                throw new InvalidArgumentException('Adjustment is outside the authorized merchant site.');
            }

            if (! NetworkConversionLeg::query()->withoutGlobalScopes()->where('idempotency_key', 'adj:' . $preview->getKey() . ':' . $adjustmentReference)->exists()
                && $preview->parent_leg_id === null && in_array($preview->status, [LegStatus::Pending, LegStatus::Posted], true)) {
                if ($newCommissionMinor === null || $newCommissionMinor < 0 || $commissionEvidenceReference === null || $commissionEvidenceReference === '' || mb_strlen($commissionEvidenceReference) > 120) {
                    throw new InvalidArgumentException('External commission corrections require a non-negative new commission total and a merchant evidence reference.');
                }

                $companions = NetworkConversionLeg::query()->withoutGlobalScopes()->where('parent_leg_id', $preview->getKey())
                    ->whereIn('status', [LegStatus::Pending, LegStatus::Posted])->get();
                $currentRevenue = (int) $preview->revenue_minor + (int) $companions->sum('revenue_minor');
                $targetRevenue = $newRevenueMinor ?? $currentRevenue + (int) $deltaRevenueMinor;
                $currentCommission = (int) $preview->commission_minor + (int) $companions->sum('commission_minor');

                if ($targetRevenue < 0 || $targetRevenue === $currentRevenue) {
                    throw new InvalidArgumentException('Adjustment must change revenue and cannot reduce it below zero.');
                }

                $subject = $verification->correctionSubject($preview, 'adjust', $adjustmentReference, $currentRevenue, $targetRevenue, $currentCommission, $newCommissionMinor, $commissionEvidenceReference);
                $proof = $subject === null ? null : $verification->acquire($subject);
            }
        }

        $connection = (new NetworkConversionLeg)->getConnection();
        [$adjustment, $original] = $connection->transaction(function () use ($legId, $adjustmentReference, $deltaRevenueMinor, $reason, $newRevenueMinor, $newCommissionMinor, $commissionEvidenceReference, $sourceCorrection, $remote, $connection, $authorizedSiteId, $proof, $verification): array {
            $original = NetworkConversionLeg::query()
                ->withoutGlobalScopes()
                ->whereKey($legId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($authorizedSiteId !== null && $original->site_id !== $authorizedSiteId) {
                throw new InvalidArgumentException('Adjustment is outside the authorized merchant site.');
            }

            if ($original->parent_leg_id !== null) {
                throw new InvalidArgumentException('Companion legs cannot be adjusted.');
            }

            if ($original->managed_program_id !== null) {
                if ($newCommissionMinor !== null || $commissionEvidenceReference !== null) {
                    throw new InvalidArgumentException('Managed commission corrections are calculated by the canonical program.');
                }
            } elseif ($newCommissionMinor === null || $newCommissionMinor < 0 || $commissionEvidenceReference === null || $commissionEvidenceReference === '' || mb_strlen($commissionEvidenceReference) > 120) {
                throw new InvalidArgumentException('External commission corrections require a non-negative new commission total and a merchant evidence reference.');
            }

            $idempotencyKey = 'adj:' . $original->getKey() . ':' . $adjustmentReference;

            $existing = NetworkConversionLeg::query()
                ->withoutGlobalScopes()
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing instanceof NetworkConversionLeg) {
                if ((($remote || $original->source_event_key !== null) && $original->managed_program_id !== null && ! isset($existing->metadata['source_correction_evidence']))
                    || ($sourceCorrection !== null && $existing->source_event_key !== $sourceCorrection->key())) {
                    throw new InvalidArgumentException('Adjustment reference does not match verified source correction.');
                }

                $sourceCorrection?->assertReplay($original->toSnapshot(), $adjustmentReference, 'adjust', $existing->metadata['source_correction_evidence'] ?? null);

                if (($existing->metadata['requested_delta_revenue_minor'] ?? null) !== $deltaRevenueMinor
                    || ($existing->metadata['requested_new_revenue_minor'] ?? null) !== $newRevenueMinor
                    || ($existing->metadata['requested_new_commission_minor'] ?? null) !== $newCommissionMinor
                    || ($existing->metadata['commission_evidence_reference'] ?? null) !== $commissionEvidenceReference) {
                    throw new InvalidArgumentException('Adjustment reference conflicts with an existing request.');
                }

                if ($original->status === LegStatus::Posted && $original->fulfilled_at !== null && $existing->status === LegStatus::Posted) {
                    $this->propagation->execute($original, $existing);
                }

                return [$existing, $original];
            }

            if (! in_array($original->status, [LegStatus::Pending, LegStatus::Posted], true)) {
                throw new InvalidArgumentException('Only pending or posted conversions can be adjusted.');
            }

            $companions = NetworkConversionLeg::query()->withoutGlobalScopes()
                ->where('parent_leg_id', $original->getKey())
                ->whereIn('status', [LegStatus::Pending, LegStatus::Posted])
                ->lockForUpdate()->get();

            $currentRevenue = (int) $original->revenue_minor + (int) $companions->sum('revenue_minor');
            $targetRevenue = $newRevenueMinor ?? $currentRevenue + (int) $deltaRevenueMinor;
            $delta = $targetRevenue - $currentRevenue;

            if (($remote || $original->source_event_key !== null) && $original->managed_program_id !== null && $sourceCorrection === null) {
                throw new InvalidArgumentException('Managed remote adjustment requires verified source correction.');
            }

            if ($sourceCorrection !== null) {
                $sourceCorrection->assertMatches($original->toSnapshot(), $adjustmentReference, 'adjust', $currentRevenue, $targetRevenue);
                app(ProgramAttributionAuthority::class)->assertManagedCorrectionClaim($sourceCorrection, spl_object_id($connection));

                if (NetworkConversionLeg::query()->withoutGlobalScopes()->where('source_event_key', $sourceCorrection->key())->exists()) {
                    throw new InvalidArgumentException('Source correction is already bound to a commercial event.');
                }
            }

            if ($targetRevenue < 0 || $delta === 0) {
                throw new InvalidArgumentException('Adjustment must change revenue and cannot reduce it below zero.');
            }

            $currentCommission = (int) $original->commission_minor + (int) $companions->sum('commission_minor');
            $currentFee = (int) $original->fee_minor + (int) $companions->sum('fee_minor');
            if ($original->managed_program_id !== null) {
                $schedule = $original->metadata['managed_commission_schedule'] ?? null;

                if (! is_array($schedule)) {
                    throw new InvalidArgumentException('Managed adjustment requires the originally accepted commission terms.');
                }

                if (! app()->bound(ManagedProgramCommission::class)) {
                    throw AffiliatesNotInstalled::forFeature('managed commission adjustment');
                }

                $targetCommission = app(ManagedProgramCommission::class)->reprice($schedule, $targetRevenue);
            } else {
                $targetCommission = $newCommissionMinor;
            }

            $subject = $verification->correctionSubject($original, 'adjust', $adjustmentReference, $currentRevenue, $targetRevenue, $currentCommission, $targetCommission, $commissionEvidenceReference);
            $externalService = $subject === null ? null : $verification->accept($subject, $proof);

            $targetFee = min($targetCommission, (int) round($targetCommission * $original->fee_bp / 10000));
            $deltaCommission = $targetCommission - $currentCommission;
            $deltaFee = $targetFee - $currentFee;
            $deltaPayout = $deltaCommission - $deltaFee;
            $occurredAt = $sourceCorrection?->occurredAt->startOfSecond() ?? $externalService?->occurredAt->startOfSecond() ?? CarbonImmutable::now();

            $adjustmentId = (string) Str::uuid7();
            $this->funding->adjust(
                $original->offer_id,
                $original->site_id ?? throw new InvalidArgumentException('Commercial adjustment requires a merchant site.'),
                $deltaCommission,
                $deltaPayout,
                $original->commission_currency,
                $occurredAt,
                spl_object_id($connection),
                (string) $original->getKey(),
                $adjustmentReference,
                $adjustmentId,
            );

            $adjustmentAttributes = [
                'link_id' => $original->link_id,
                'canonical_tracking_link_id' => $original->canonical_tracking_link_id,
                'verified_click_id' => $original->verified_click_id,
                'verified_clicked_at' => $original->verified_clicked_at,
                'canonical_promotion_code_id' => $original->canonical_promotion_code_id,
                'offer_id' => $original->offer_id,
                'managed_program_id' => $original->managed_program_id,
                'participation_grant_id' => $original->participation_grant_id,
                'participation_accepted_at' => $original->participation_accepted_at,
                'payout_operator' => $original->payout_operator,
                'site_id' => $original->site_id,
                'affiliate_id' => $original->affiliate_id,
                'link_code' => $original->link_code,
                'idempotency_key' => $idempotencyKey,
                'parent_leg_id' => $original->getKey(),
                'source_event_key' => $sourceCorrection?->key(),
                'external_service_evidence_key' => $externalService?->key(),
                'adjustment_sequence' => (int) $companions->max('adjustment_sequence') + 1,
                'revenue_minor' => $delta,
                'revenue_currency' => $original->revenue_currency,
                'commission_minor' => $deltaCommission,
                'commission_currency' => $original->commission_currency,
                'fee_minor' => $deltaFee,
                'fee_bp' => $original->fee_bp,
                'payout_minor' => $deltaPayout,
                'tier_rate_bp' => $original->tier_rate_bp,
                'tier_min_volume_minor' => $original->tier_min_volume_minor,
                'external_reference' => $original->external_reference,
                'event_type' => $original->event_type,
                'status' => $original->status,
                'coupon_code' => $original->coupon_code,
                'sub_id' => $original->sub_id,
                'sub_id_2' => $original->sub_id_2,
                'sub_id_3' => $original->sub_id_3,
                'locks_at' => $original->locks_at,
                'locked_at' => $original->locked_at,
                'metadata' => [
                    'adjustment_reference' => $adjustmentReference,
                    'adjustment_reason' => $reason,
                    'requested_delta_revenue_minor' => $deltaRevenueMinor,
                    'requested_new_revenue_minor' => $newRevenueMinor,
                    'requested_new_commission_minor' => $newCommissionMinor,
                    'commission_evidence_reference' => $commissionEvidenceReference,
                    'source_correction_evidence' => $sourceCorrection?->toArray(),
                    'external_service_evidence' => $externalService?->audit(),
                ],
                'occurred_at' => $occurredAt,
            ];
            $adjustment = new NetworkConversionLeg($adjustmentAttributes);
            $adjustment->id = $adjustmentId;

            if (! $adjustment->save()) {
                throw new RuntimeException('Conversion adjustment creation was cancelled.');
            }

            if ($original->link_id !== null) {
                $this->attribution->recordLinkCounters((string) $original->link_id, $delta, 0);
            }

            if ($original->fulfilled_at !== null) {
                $this->propagation->execute($original, $adjustment);
            }

            return [$adjustment, $original];
        }, attempts: 3);

        if (! $adjustment->wasRecentlyCreated) {
            $postbacks = $this->postbacks ?? (app()->bound(PostbacksApi::class) ? app(PostbacksApi::class) : null);
            $postbacks?->enqueueForLeg($adjustment->toSnapshot(), PostbackEventType::ConversionAdjusted);

            return $adjustment;
        }

        event(new ConversionAdjusted($original->toSnapshot(), $adjustment->toSnapshot(), $reason));

        return $adjustment;
    }
}
