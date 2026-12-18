<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Exceptions\CommercialEventConflict;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\ResolveLegOwnerQuery;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\ResolveLocalOrderLeg;
use AIArmada\CommerceSupport\Support\OwnerContext;
use RuntimeException;

final class SupersedeConversionLeg
{
    public function __construct(
        private readonly ResolveLegOwnerQuery $owners,
    ) {}

    /**
     * @param  array<string, mixed>  $decisionMetadata
     */
    public function execute(NetworkConversionLeg $leg, string $reason, array $decisionMetadata = []): NetworkConversionLeg
    {
        return OwnerContext::withOwner($this->owners->forLeg($leg), fn (): NetworkConversionLeg => $this->supersede($leg, $reason, $decisionMetadata));
    }

    /**
     * @param  array<string, mixed>  $decisionMetadata
     */
    private function supersede(NetworkConversionLeg $leg, string $reason, array $decisionMetadata): NetworkConversionLeg
    {
        return $leg->getConnection()->transaction(function () use ($leg, $reason, $decisionMetadata): NetworkConversionLeg {
            $order = $leg->local_order_id === null ? null : app(ResolveLocalOrderLeg::class)->lockOrder($leg->local_order_id, spl_object_id($leg->getConnection()));
            $locked = NetworkConversionLeg::query()
                ->withoutGlobalScopes()
                ->whereKey($leg->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== LegStatus::Provisional) {
                return $locked;
            }

            unset($decisionMetadata['local_attribution_evidence'], $decisionMetadata['source_event_evidence'], $decisionMetadata['source_correction_evidence'], $decisionMetadata['managed_commission_schedule'], $decisionMetadata['managed_pricing_facts_hash'], $decisionMetadata['managed_pricing_context'], $decisionMetadata['external_commission_outcome'], $decisionMetadata['external_service_evidence'], $decisionMetadata['fulfilled'], $decisionMetadata['unfulfillable'], $decisionMetadata['reconciliation_required'], $decisionMetadata['adjustment_reference'], $decisionMetadata['adjustment_reason'], $decisionMetadata['reverses_id'], $decisionMetadata['superseded_reason'], $decisionMetadata['attribution_policy_rejection']);

            if ($locked->managed_program_id !== null) {
                if ($order === null || $locked->local_order_id !== (string) $order->getKey()) {
                    throw new CommercialEventConflict('Managed provisional supersession requires its bound native order.');
                }

                $decisionMetadata = array_merge($decisionMetadata, app(ResolveLocalOrderLeg::class)->assertDecision($order, $locked, 'engine'));
                $reason = $decisionMetadata['attribution_decision_reason'];
            }

            $metadata = array_merge($locked->metadata ?? [], ['superseded_reason' => $reason], $decisionMetadata);
            unset($metadata['managed_commission_schedule'], $metadata['managed_pricing_facts_hash'], $metadata['managed_pricing_context']);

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
        });
    }
}
