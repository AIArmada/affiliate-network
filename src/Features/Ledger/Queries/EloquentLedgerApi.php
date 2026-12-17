<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Queries;

use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\NetworkLegSnapshot;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\CheckOfferCaps;
use AIArmada\AffiliateNetwork\Features\Ledger\Api\ConversionSignalReader;
use AIArmada\AffiliateNetwork\Features\Ledger\Api\LedgerApi;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use LogicException;

final class EloquentLedgerApi implements ConversionSignalReader, LedgerApi
{
    public function __construct(
        private readonly CheckOfferCaps $caps,
        private readonly SitesApi $sites,
    ) {}

    public function isOfferCapped(string $offerId, ?string $affiliateId = null, int $proposedPayoutMinor = 0): ?string
    {
        return $this->caps->checkReason($offerId, $affiliateId, $proposedPayoutMinor);
    }

    public function lockAcceptedCommercialLeg(string $legId, int $connectionIdentity): ?NetworkLegSnapshot
    {
        $connection = (new NetworkConversionLeg)->getConnection();

        if (spl_object_id($connection) !== $connectionIdentity || $connection->transactionLevel() === 0 || (new MerchantStatement)->getConnection() !== $connection) {
            throw new LogicException('Accepted commercial handoff requires a shared active transaction.');
        }

        if (! Str::isUuid($legId)) {
            return null;
        }

        $leg = NetworkConversionLeg::query()->withoutGlobalScopes()->whereKey($legId)
            ->whereNull('parent_leg_id')->where('status', LegStatus::Posted)
            ->where('payout_operator', PayoutOperator::AffiliateLedger)
            ->lockForUpdate()->first();

        if ($leg === null || ($leg->participation_grant_id !== null && $leg->participation_accepted_at === null) || $leg->site_id === null || $leg->locked_at === null
            || $leg->locked_at->gt(CarbonImmutable::now()) || ($leg->locks_at !== null && $leg->locks_at->gt(CarbonImmutable::now()))) {
            return null;
        }

        $site = $this->sites->lockSiteUnscoped($leg->site_id, $connectionIdentity);

        if ($site === null || ! $site->isVerified()) {
            return null;
        }

        if ($site->requireSettledForPayout) {
            $statement = $leg->statement_id === null ? null : MerchantStatement::query()->withoutGlobalScopes()->whereKey($leg->statement_id)->sharedLock()->first();

            if ($statement === null || $statement->site_id !== $leg->site_id || $statement->currency !== $leg->commission_currency || ! $statement->hasConfirmedPayment()) {
                return null;
            }
        }

        return $leg->toSnapshot();
    }

    public function lockCommercialCorrection(string $legId, string $affiliateId, ?string $adjustmentReference, int $connectionIdentity): ?NetworkLegSnapshot
    {
        $connection = (new NetworkConversionLeg)->getConnection();

        if (spl_object_id($connection) !== $connectionIdentity || $connection->transactionLevel() === 0 || (new MerchantStatement)->getConnection() !== $connection) {
            throw new LogicException('Commercial correction requires a shared active transaction.');
        }

        $root = NetworkConversionLeg::query()->withoutGlobalScopes()->whereKey($legId)
            ->whereNull('parent_leg_id')->where('affiliate_id', $affiliateId)
            ->where('payout_operator', PayoutOperator::AffiliateLedger)
            ->lockForUpdate()->first();

        if ($root === null || $root->site_id === null || $root->fulfilled_at === null
            || $root->status !== ($adjustmentReference === null ? LegStatus::Reversed : LegStatus::Posted)) {
            return null;
        }

        $key = $adjustmentReference === null ? 'rev:' . $root->getKey() : 'adj:' . $root->getKey() . ':' . $adjustmentReference;
        $correction = NetworkConversionLeg::query()->withoutGlobalScopes()
            ->where('parent_leg_id', $root->getKey())->where('idempotency_key', $key)
            ->where('status', $adjustmentReference === null ? LegStatus::Reversed : LegStatus::Posted)
            ->lockForUpdate()->first();

        if ($correction === null || $correction->affiliate_id !== $root->affiliate_id
            || $correction->site_id !== $root->site_id || $correction->managed_program_id !== $root->managed_program_id
            || $correction->commission_currency !== $root->commission_currency
            || $correction->payout_operator !== $root->payout_operator
            || ($root->source_event_key !== null && ($correction->source_event_key === null || ! isset($correction->metadata['source_correction_evidence'])))) {
            return null;
        }

        if ($adjustmentReference !== null && $correction->payout_minor > 0) {
            $site = $this->sites->lockSiteUnscoped($root->site_id, $connectionIdentity);
            if ($site === null || ! $site->isVerified()) {
                return null;
            }

            if ($site->requireSettledForPayout) {
                $statement = $correction->statement_id === null ? null : MerchantStatement::query()->withoutGlobalScopes()->whereKey($correction->statement_id)->sharedLock()->first();

                if ($statement === null || $statement->site_id !== $root->site_id || $statement->currency !== $correction->commission_currency || ! $statement->hasConfirmedPayment()) {
                    return null;
                }
            }
        }

        return $correction->toSnapshot();
    }

    public function findLegByIdempotencyKeyUnscoped(string $idempotencyKey): ?NetworkLegSnapshot
    {
        return NetworkConversionLeg::query()
            ->withoutGlobalScopes()
            ->where('idempotency_key', $idempotencyKey)
            ->first()
            ?->toSnapshot();
    }

    public function findLocalOrderLegUnscoped(string $localOrderId): ?NetworkLegSnapshot
    {
        if (! Str::isUuid($localOrderId)) {
            return null;
        }

        return NetworkConversionLeg::query()->withoutGlobalScopes()
            ->where('local_order_id', $localOrderId)->whereNull('parent_leg_id')->first()?->toSnapshot();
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

            if ($couponCode !== null && $couponCode !== '') {
                $query->where('coupon_code', mb_strtoupper(mb_trim($couponCode)));
            }
        } elseif ($couponCode !== null && $couponCode !== '' && $siteId !== null) {
            $query->where('coupon_code', mb_strtoupper(mb_trim($couponCode)));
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
            $metrics[(string) $offerId] = ['conversions' => 0, 'reversed' => 0, 'payout_by_currency' => [], 'revenue_by_currency' => []];
        }

        $rows = NetworkConversionLeg::query()
            ->withoutGlobalScopes()
            ->whereIn('offer_id', array_keys($metrics))
            ->where('occurred_at', '>=', $since)
            ->whereIn('status', [LegStatus::Pending, LegStatus::Posted, LegStatus::Reversed])
            ->where(static fn ($query) => $query->whereNull('parent_leg_id')->orWhereNotNull('adjustment_sequence'))
            ->selectRaw('offer_id, status, UPPER(commission_currency) as commission_currency, UPPER(revenue_currency) as revenue_currency, COUNT(CASE WHEN parent_leg_id IS NULL THEN 1 END) as conversions, SUM(revenue_minor) as revenue_minor, SUM(payout_minor) as payout_minor')
            ->groupBy('offer_id', 'status')
            ->groupByRaw('UPPER(commission_currency), UPPER(revenue_currency)')
            ->get();

        foreach ($rows as $row) {
            $offerId = (string) $row['offer_id'];
            $metrics[$offerId] ??= ['conversions' => 0, 'reversed' => 0, 'payout_by_currency' => [], 'revenue_by_currency' => []];

            $count = (int) $row['conversions'];

            if ($row['status'] === LegStatus::Reversed) {
                $metrics[$offerId]['reversed'] += $count;

                continue;
            }

            $metrics[$offerId]['conversions'] += $count;

            $payoutCurrency = mb_strtoupper((string) ($row['commission_currency'] ?? ''));
            $metrics[$offerId]['payout_by_currency'][$payoutCurrency] = ($metrics[$offerId]['payout_by_currency'][$payoutCurrency] ?? 0) + (int) $row['payout_minor'];

            $revenueCurrency = $row['revenue_currency'] === null ? '' : mb_strtoupper((string) $row['revenue_currency']);
            $metrics[$offerId]['revenue_by_currency'][$revenueCurrency] = ($metrics[$offerId]['revenue_by_currency'][$revenueCurrency] ?? 0) + (int) $row['revenue_minor'];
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
