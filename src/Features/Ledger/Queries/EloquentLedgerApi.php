<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Queries;

use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\NetworkLegSnapshot;
use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\CheckOfferCaps;
use AIArmada\AffiliateNetwork\Features\Ledger\Api\ConversionSignalReader;
use AIArmada\AffiliateNetwork\Features\Ledger\Api\LedgerApi;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use Carbon\CarbonImmutable;

final class EloquentLedgerApi implements ConversionSignalReader, LedgerApi
{
    public function __construct(
        private readonly CheckOfferCaps $caps,
    ) {}

    public function isOfferCapped(string $offerId, ?string $affiliateId = null, int $proposedPayoutMinor = 0): ?string
    {
        return $this->caps->checkReason($offerId, $affiliateId, $proposedPayoutMinor);
    }

    public function findLegByIdempotencyKeyUnscoped(string $idempotencyKey): ?NetworkLegSnapshot
    {
        return NetworkConversionLeg::query()
            ->withoutGlobalScopes()
            ->where('idempotency_key', $idempotencyKey)
            ->first()
            ?->toSnapshot();
    }

    public function findLegByLinkOrCouponUnscoped(
        ?string $linkId,
        ?string $couponCode,
        string $externalReference,
        string $eventType = 'purchase',
        ?string $siteId = null,
        ?string $offerId = null,
    ): ?NetworkLegSnapshot {
        $query = NetworkConversionLeg::query()
            ->withoutGlobalScopes()
            ->where('external_reference', $externalReference)
            ->where('event_type', $eventType);

        if ($siteId !== null) {
            $query->where('site_id', $siteId);
        }

        if ($linkId !== null && $linkId !== '') {
            $query->where('link_id', $linkId);
        } elseif ($couponCode !== null && $couponCode !== '' && $siteId !== null) {
            $query->whereNull('link_id')->where('coupon_code', mb_strtoupper(mb_trim($couponCode)));
        } elseif ($offerId !== null && $offerId !== '') {
            $query->whereNull('link_id')->whereNull('coupon_code')->where('offer_id', $offerId);
        } else {
            return null;
        }

        $matches = $query->whereNull('parent_leg_id')->limit(2)->get();

        return $matches->count() === 1 ? $matches->first()?->toSnapshot() : null;
    }

    public function offerConversionMetrics(array $offerIds, CarbonImmutable $since): array
    {
        if ($offerIds === []) {
            return [];
        }

        $metrics = [];

        foreach ($offerIds as $offerId) {
            $metrics[(string) $offerId] = ['conversions' => 0, 'reversed' => 0, 'revenue_minor' => 0, 'payout_minor' => 0];
        }

        $rows = NetworkConversionLeg::query()
            ->withoutGlobalScopes()
            ->whereIn('offer_id', array_keys($metrics))
            ->where('occurred_at', '>=', $since)
            ->whereIn('status', [LegStatus::Pending, LegStatus::Posted, LegStatus::Reversed])
            ->where(static fn ($query) => $query->whereNull('parent_leg_id')->orWhereNotNull('adjustment_sequence'))
            ->selectRaw('offer_id, status, COUNT(CASE WHEN parent_leg_id IS NULL THEN 1 END) as conversions, SUM(revenue_minor) as revenue_minor, SUM(payout_minor) as payout_minor')
            ->groupBy('offer_id', 'status')
            ->get();

        foreach ($rows as $row) {
            $offerId = (string) $row['offer_id'];
            $metrics[$offerId] ??= ['conversions' => 0, 'reversed' => 0, 'revenue_minor' => 0, 'payout_minor' => 0];

            $count = (int) $row['conversions'];

            if ($row['status'] === LegStatus::Reversed) {
                $metrics[$offerId]['reversed'] += $count;

                continue;
            }

            $metrics[$offerId]['conversions'] += $count;
            $metrics[$offerId]['revenue_minor'] += (int) $row['revenue_minor'];
            $metrics[$offerId]['payout_minor'] += (int) $row['payout_minor'];
        }

        return $metrics;
    }

    public function countPendingLegsUnscoped(): int
    {
        return NetworkConversionLeg::withoutOwnerScope()->where('status', LegStatus::Pending)->whereNull('parent_leg_id')->count();
    }

    public function countIssuedStatementsUnscoped(): int
    {
        return MerchantStatement::withoutOwnerScope()->where('status', SettlementStatus::Issued)->count();
    }

    public function findSignalConversion(string $id): ?array
    {
        $leg = NetworkConversionLeg::query()->withoutGlobalScopes()->whereKey($id)->whereNull('parent_leg_id')
            ->whereIn('status', [LegStatus::Pending, LegStatus::Posted])->first();

        return $leg === null ? null : [
            'offer_id' => $leg->offer_id,
            'affiliate_id' => $leg->affiliate_id,
            'site_id' => $leg->site_id,
            'status' => $leg->status->value,
            'occurred_at' => $leg->occurred_at->toIso8601String(),
        ];
    }
}
