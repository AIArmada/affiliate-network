<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Catalog\Queries;

use AIArmada\AffiliateNetwork\Data\OfferPerformanceMetrics;
use AIArmada\AffiliateNetwork\Features\Attribution\Api\AttributionApi;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferRecord;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\EnrollmentApi;
use AIArmada\AffiliateNetwork\Features\Ledger\Api\LedgerApi;
use AIArmada\CommerceSupport\Support\CurrencyConverter;
use Carbon\CarbonImmutable;

final class OfferMetricsQuery
{
    public function __construct(
        private readonly AttributionApi $attribution,
        private readonly LedgerApi $ledger,
        private readonly EnrollmentApi $enrollments,
        private readonly ?CurrencyConverter $converter = null,
    ) {}

    public function forOffer(OfferRecord $offer, int $windowDays = 30): OfferPerformanceMetrics
    {
        return $this->batch([$offer], $windowDays)[$offer->id];
    }

    /**
     * @param  list<OfferRecord>  $offers
     * @return array<string, float>
     */
    public function rankingScores(array $offers, string $sort, CarbonImmutable $since): array
    {
        if ($offers === []) {
            return [];
        }

        $ids = array_map(static fn (OfferRecord $offer): string => $offer->id, $offers);
        $linkTotals = $this->attribution->offerLinkTotals($ids);
        $legMetrics = $this->ledger->offerConversionMetrics($ids, $since);
        $scores = [];
        $offersById = [];

        foreach ($offers as $offer) {
            $offersById[$offer->id] = $this->offerCurrency($offer);
        }

        foreach ($ids as $id) {
            $clicks = $linkTotals[$id]['clicks'] ?? 0;
            $value = $sort === 'epc'
                ? $this->convertedPayout($legMetrics[$id]['payout_by_currency'] ?? [], $offersById[$id])
                : ($legMetrics[$id]['conversions'] ?? 0);
            $scores[$id] = self::rate($value, $clicks, $sort === 'epc' ? 2 : 4);
        }

        return $scores;
    }

    /**
     * @param  list<OfferRecord>  $offers
     * @return array<string, OfferPerformanceMetrics>
     */
    public function batch(array $offers, int $windowDays = 30): array
    {
        if ($offers === []) {
            return [];
        }

        $windowDays = max(1, $windowDays);
        $since = CarbonImmutable::now()->subDays($windowDays);
        $offerIds = array_map(static fn (OfferRecord $offer): string => $offer->id, $offers);

        $linkTotals = $this->attribution->offerLinkTotals($offerIds);
        $legMetrics = $this->ledger->offerConversionMetrics($offerIds, $since);

        $metrics = [];

        foreach ($offers as $offer) {
            $totals = $linkTotals[$offer->id] ?? ['clicks' => 0, 'conversions' => 0, 'revenue_minor' => 0];
            $legs = $legMetrics[$offer->id] ?? ['conversions' => 0, 'reversed' => 0, 'payout_by_currency' => [], 'revenue_by_currency' => []];
            $currency = $this->offerCurrency($offer);
            $payoutMinor = (int) ($legs['payout_by_currency'][$currency] ?? 0);

            $clicks = $totals['clicks'];
            $conversions = $legs['conversions'];
            $reversed = $legs['reversed'];

            $metrics[$offer->id] = new OfferPerformanceMetrics(
                offerId: $offer->id,
                clicks: $clicks,
                conversions: $conversions,
                reversedConversions: $reversed,
                revenueMinor: max(0, (int) ($legs['revenue_by_currency'][$currency] ?? 0)),
                payoutMinor: $payoutMinor,
                conversionRate: self::rate($conversions, $clicks, 4),
                reversalRate: $conversions > 0 ? round($reversed / $conversions, 4) : 0.0,
                epcMinor: self::rate($payoutMinor, $clicks, 2),
                avgApprovalHours: $this->enrollments->averageApprovalHoursForOffer($offer->id, $since),
                currency: $currency,
            );
        }

        return $metrics;
    }

    private static function rate(int $numerator, int $denominator, int $precision): float
    {
        return $denominator > 0 ? round($numerator / $denominator, $precision) : 0.0;
    }

    private function offerCurrency(OfferRecord $offer): string
    {
        return mb_strtoupper((string) ($offer->currency ?? config('affiliate-network.currency.default', 'MYR')));
    }

    /** @param array<string, int> $payoutByCurrency */
    private function convertedPayout(array $payoutByCurrency, string $offerCurrency): int
    {
        $amountMinor = (int) ($payoutByCurrency[$offerCurrency] ?? 0);
        $defaultCurrency = mb_strtoupper((string) config('affiliate-network.currency.default', 'MYR'));

        if ($amountMinor === 0 || $offerCurrency === $defaultCurrency) {
            return $amountMinor;
        }

        return ($this->converter ?? app(CurrencyConverter::class))->convertMinor($amountMinor, $offerCurrency, $defaultCurrency) ?? 0;
    }
}
