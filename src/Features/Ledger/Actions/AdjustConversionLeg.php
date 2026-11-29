<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Events\ConversionAdjusted;
use AIArmada\AffiliateNetwork\Features\Attribution\Api\AttributionApi;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\ResolveLegOwnerQuery;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class AdjustConversionLeg
{
    public function __construct(
        private readonly SitesApi $sites,
        private readonly AttributionApi $attribution,
        private readonly ResolveLegOwnerQuery $owners,
        private readonly PropagateLedgerAdjustment $propagation,
    ) {}

    public function execute(
        string $legId,
        string $adjustmentReference,
        ?int $deltaRevenueMinor,
        string $reason,
        ?int $newRevenueMinor = null,
    ): NetworkConversionLeg {
        if (mb_trim($adjustmentReference) === '') {
            throw new InvalidArgumentException('Adjustments require a non-empty adjustment reference.');
        }

        if (($deltaRevenueMinor === null) === ($newRevenueMinor === null)) {
            throw new InvalidArgumentException('Provide exactly one revenue delta or new revenue amount.');
        }

        $preview = NetworkConversionLeg::query()
            ->withoutGlobalScopes()
            ->whereKey($legId)
            ->firstOrFail();

        $owner = $this->owners->forLeg($preview);

        return OwnerContext::withOwner($owner, fn (): NetworkConversionLeg => $this->adjust(
            $legId,
            $adjustmentReference,
            $deltaRevenueMinor,
            $reason,
            $newRevenueMinor,
        ));
    }

    private function adjust(
        string $legId,
        string $adjustmentReference,
        ?int $deltaRevenueMinor,
        string $reason,
        ?int $newRevenueMinor,
    ): NetworkConversionLeg {
        [$adjustment, $original] = DB::transaction(function () use ($legId, $adjustmentReference, $deltaRevenueMinor, $reason, $newRevenueMinor): array {
            $original = NetworkConversionLeg::query()
                ->withoutGlobalScopes()
                ->whereKey($legId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($original->parent_leg_id !== null) {
                throw new InvalidArgumentException('Companion legs cannot be adjusted.');
            }

            $idempotencyKey = 'adj:' . $original->getKey() . ':' . $adjustmentReference;

            $existing = NetworkConversionLeg::query()
                ->withoutGlobalScopes()
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing instanceof NetworkConversionLeg) {
                if (($existing->metadata['requested_delta_revenue_minor'] ?? null) !== $deltaRevenueMinor
                    || ($existing->metadata['requested_new_revenue_minor'] ?? null) !== $newRevenueMinor) {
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

            if ($targetRevenue < 0 || $delta === 0) {
                throw new InvalidArgumentException('Adjustment must change revenue and cannot reduce it below zero.');
            }

            $currentCommission = (int) $original->commission_minor + (int) $companions->sum('commission_minor');
            $currentFee = (int) $original->fee_minor + (int) $companions->sum('fee_minor');
            $ratio = (int) $original->revenue_minor === 0 ? null : $targetRevenue / (int) $original->revenue_minor;
            $deltaCommission = $ratio === null ? 0 : (int) round((int) $original->commission_minor * $ratio) - $currentCommission;
            $deltaFee = $ratio === null ? 0 : (int) round((int) $original->fee_minor * $ratio) - $currentFee;
            $deltaPayout = $deltaCommission - $deltaFee;

            $adjustment = NetworkConversionLeg::create([
                'link_id' => $original->link_id,
                'offer_id' => $original->offer_id,
                'site_id' => $original->site_id,
                'affiliate_id' => $original->affiliate_id,
                'link_code' => $original->link_code,
                'idempotency_key' => $idempotencyKey,
                'parent_leg_id' => $original->getKey(),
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
                ],
                'occurred_at' => CarbonImmutable::now(),
            ]);

            if ($original->link_id !== null) {
                $this->attribution->recordLinkCounters((string) $original->link_id, $delta, 0);
            }

            $site = $original->site_id === null ? null : $this->sites->findByIdUnscoped((string) $original->site_id);

            if ($site !== null && $site->prepaidBalanceMinor !== null && $deltaCommission !== 0) {
                $this->sites->adjustPrepaidBalance((string) $site->id, -$deltaCommission);
            }

            if ($original->fulfilled_at !== null) {
                $this->propagation->execute($original, $adjustment);
            }

            return [$adjustment, $original];
        }, attempts: 3);

        if (! $adjustment->wasRecentlyCreated) {
            return $adjustment;
        }

        event(new ConversionAdjusted($original->toSnapshot(), $adjustment->toSnapshot(), $reason));

        return $adjustment;
    }
}
