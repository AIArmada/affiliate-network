<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Data\ExternalCommissionOutcome;
use AIArmada\AffiliateNetwork\Data\ExternalServiceSubject;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Exceptions\CommercialEventConflict;
use AIArmada\AffiliateNetwork\Exceptions\ProgramPolicyAcceptanceRequired;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\EnrollmentApi;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\ResolveLegOwnerQuery;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\ResolveLocalOrderLeg;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\AffiliateNetwork\Platform\AffiliateProfileGuard;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use RuntimeException;

final class ConfirmConversionLeg
{
    public function __construct(
        private readonly CatalogApi $catalog,
        private readonly SitesApi $sites,
        private readonly ResolveLegOwnerQuery $owners,
        private readonly ReserveConversionFunding $funding,
        private readonly ResolveManagedCommission $managed,
        private readonly AffiliateProfileGuard $profiles,
        private readonly EnrollmentApi $enrollments,
    ) {}

    /**
     * @param  array<string, mixed>  $decisionMetadata
     */
    public function execute(NetworkConversionLeg $leg, array $decisionMetadata = []): NetworkConversionLeg
    {
        return OwnerContext::withOwner($this->owners->forLeg($leg), fn (): NetworkConversionLeg => $this->confirm($leg, $decisionMetadata));
    }

    /**
     * @param  array<string, mixed>  $decisionMetadata
     */
    private function confirm(NetworkConversionLeg $leg, array $decisionMetadata): NetworkConversionLeg
    {
        $connection = $leg->getConnection();

        return $connection->transaction(function () use ($leg, $decisionMetadata, $connection): NetworkConversionLeg {
            $order = $leg->local_order_id === null ? null : app(ResolveLocalOrderLeg::class)->lockOrder($leg->local_order_id, spl_object_id($connection));
            $this->profiles->lockForWrite($leg->affiliate_id, spl_object_id($connection));
            $locked = NetworkConversionLeg::query()
                ->withoutGlobalScopes()
                ->whereKey($leg->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== LegStatus::Provisional) {
                return $locked;
            }

            $offer = $this->catalog->lockOfferUnscoped((string) $locked->offer_id, spl_object_id($connection));
            $siteId = $locked->site_id ?? throw new InvalidArgumentException('Conversion confirmation requires a merchant site.');
            $site = $this->sites->lockSiteUnscoped($siteId, spl_object_id($connection));

            $lockingDays = $this->lockingDays($offer?->lockingDays, $site?->defaultLockingDays);
            $occurredAt = $locked->occurred_at ?? CarbonImmutable::now();
            unset($decisionMetadata['local_attribution_evidence'], $decisionMetadata['source_event_evidence'], $decisionMetadata['source_correction_evidence'], $decisionMetadata['managed_commission_schedule'], $decisionMetadata['managed_pricing_facts_hash'], $decisionMetadata['managed_pricing_context'], $decisionMetadata['external_commission_outcome'], $decisionMetadata['external_service_evidence'], $decisionMetadata['fulfilled'], $decisionMetadata['unfulfillable'], $decisionMetadata['reconciliation_required'], $decisionMetadata['adjustment_reference'], $decisionMetadata['adjustment_reason'], $decisionMetadata['reverses_id'], $decisionMetadata['superseded_reason'], $decisionMetadata['attribution_policy_rejection']);
            $metadata = array_merge($locked->metadata ?? [], $decisionMetadata);

            if ($offer === null || $offer->managedProgramId !== $locked->managed_program_id || $offer->siteId !== $siteId || $offer->payoutOperator !== $locked->payout_operator) {
                throw new InvalidArgumentException('The conversion program authority no longer matches its offer.');
            }

            if ($locked->managed_program_id !== null) {
                if ($order === null || $locked->local_order_id !== (string) $order->getKey()) {
                    throw new CommercialEventConflict('Managed provisional confirmation requires its bound native order.');
                }

                $decision = app(ResolveLocalOrderLeg::class)->assertDecision($order, $locked, 'network');
                $metadata = array_merge($metadata, $decision);
                $pricingFacts = app(ResolveLocalOrderLeg::class)->pricingFacts($order);
                $recordedFactsHash = $locked->metadata['managed_pricing_facts_hash'] ?? null;

                if (! is_string($recordedFactsHash) || ! hash_equals($recordedFactsHash, app(ResolveLocalOrderLeg::class)->pricingFactsHash($pricingFacts))) {
                    throw new CommercialEventConflict('Managed provisional confirmation pricing facts do not match the recorded order facts.');
                }

                if ($site === null) {
                    throw new InvalidArgumentException('Managed conversion requires a merchant site.');
                }

                try {
                    $allocation = $this->managed->execute(
                        $offer,
                        $site,
                        (string) $locked->affiliate_id,
                        $locked->revenue_minor,
                        $locked->commission_currency,
                        $locked->event_type,
                        $occurredAt,
                        true,
                        spl_object_id($connection),
                        $pricingFacts,
                    );
                } catch (ProgramPolicyAcceptanceRequired $exception) {
                    $metadata = array_merge($metadata, [
                        'superseded_reason' => 'program_policy_acceptance_required',
                        'attribution_policy_rejection' => [
                            'policy_version_id' => $exception->policyVersionId,
                            'affiliate_id' => $exception->affiliateId,
                            'reason' => 'program_policy_acceptance_required',
                        ],
                    ]);

                    if (! $locked->forceFill([
                        'status' => LegStatus::Superseded,
                        'commission_minor' => 0,
                        'fee_minor' => 0,
                        'fee_bp' => 0,
                        'payout_minor' => 0,
                        'tier_rate_bp' => null,
                        'tier_min_volume_minor' => null,
                        'metadata' => $metadata,
                    ])->save()) {
                        throw new RuntimeException('Conversion supersession was cancelled.');
                    }

                    return $locked;
                }
                if ($allocation['grantId'] !== $locked->participation_grant_id || ($allocation['grantId'] !== null && ($occurredAt->gt(CarbonImmutable::now()) || ! $this->enrollments->allowsPromotionUnscoped($offer, $locked->affiliate_id, spl_object_id($connection))))) {
                    throw new InvalidArgumentException('Conversion participation changed before confirmation.');
                }

                $metadata['managed_commission_schedule'] = $allocation['schedule'];
                $metadata['managed_pricing_context'] = $allocation['pricingContext'];
                $metadata['commercial_agreement'] = $allocation['agreement'];
                $agreement = is_array($allocation['agreement']) ? $allocation['agreement'] : [];
                $locked->forceFill([
                    'participation_accepted_at' => $allocation['grantId'] !== null ? CarbonImmutable::now() : null,
                    'agreement_id' => is_string($agreement['id'] ?? null) ? $agreement['id'] : null,
                    'agreement_version' => is_int($agreement['version'] ?? null) ? $agreement['version'] : null,
                    'settlement_responsibility' => is_string($agreement['settlement_responsibility'] ?? null) ? $agreement['settlement_responsibility'] : null,
                    'payment_terms_days' => is_int($agreement['payment_terms_days'] ?? null) ? $agreement['payment_terms_days'] : 0,
                    'commission_minor' => $allocation['commission'],
                    'fee_minor' => $allocation['fee'],
                    'fee_bp' => $allocation['feeBp'],
                    'payout_minor' => $allocation['payout'],
                ]);
            } else {
                if (ExternalServiceSubject::applies($locked->event_type) && $locked->external_service_evidence_key === null) {
                    throw new InvalidArgumentException('External service confirmation requires accepted independent evidence.');
                }

                $outcome = $locked->metadata['external_commission_outcome'] ?? null;

                if (! is_array($outcome)) {
                    throw new InvalidArgumentException('An external conversion cannot be confirmed without an authoritative commission outcome.');
                }

                $external = ExternalCommissionOutcome::fromArray($outcome);
                $external->assertEvent($siteId, $locked->external_reference, $locked->event_type);

                if ($external->commissionMinor !== $locked->commission_minor || $external->currency !== $locked->commission_currency) {
                    throw new InvalidArgumentException('External commission evidence does not match the provisional conversion.');
                }
            }

            if ($locked->commission_minor > 0 && $site?->budgetCurrency !== null && mb_strtoupper($site->budgetCurrency) !== $locked->commission_currency) {
                throw new InvalidArgumentException('Commission currency does not match merchant funding currency.');
            }

            $this->funding->execute(
                (string) $locked->offer_id,
                (string) $locked->affiliate_id,
                $siteId,
                $locked->commission_minor,
                $locked->payout_minor,
                $locked->commission_currency,
                $occurredAt,
                spl_object_id($connection),
                (string) $locked->getKey(),
            );

            if ($lockingDays > 0) {
                if (! $locked->forceFill([
                    'status' => LegStatus::Pending,
                    'locks_at' => $occurredAt->addDays($lockingDays),
                    'locked_at' => null,
                    'metadata' => $metadata === [] ? null : $metadata,
                ])->save()) {
                    throw new RuntimeException('Conversion confirmation was cancelled.');
                }

                return $locked;
            }

            if (! $locked->forceFill([
                'status' => LegStatus::Posted,
                'locks_at' => null,
                'locked_at' => CarbonImmutable::now(),
                'metadata' => $metadata === [] ? null : $metadata,
            ])->save()) {
                throw new RuntimeException('Conversion confirmation was cancelled.');
            }

            return $locked;
        }, attempts: 3);
    }

    private function lockingDays(?int $offerLockingDays, ?int $siteLockingDays): int
    {
        if ($offerLockingDays !== null && $offerLockingDays > 0) {
            return $offerLockingDays;
        }

        if ($siteLockingDays !== null && $siteLockingDays > 0) {
            return $siteLockingDays;
        }

        return max(0, (int) config('affiliate-network.locking.default_days', 0));
    }
}
