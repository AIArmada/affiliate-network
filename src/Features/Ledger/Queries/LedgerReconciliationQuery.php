<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Queries;

use AIArmada\AffiliateNetwork\Contracts\NetworkLedger;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Features\Attribution\Api\AttributionApi;
use AIArmada\AffiliateNetwork\Features\Attribution\Api\OfferLinkRecord;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use Closure;
use Illuminate\Support\Collection;

final class LedgerReconciliationQuery
{
    public function __construct(
        private readonly AttributionApi $attribution,
        private readonly ?NetworkLedger $ledger = null,
    ) {}

    /**
     * @return array{link_id: string, match: bool, network: array{conversions: int, revenue_minor: int, currency: string|null}, legs: array{total: int, posted: int, provisional: int, superseded: int, reversed: int}, differences: list<string>}
     */
    public function reconcileLink(string $linkId): array
    {
        $link = $this->attribution->findLinkByIdUnscoped($linkId);
        $linkCurrency = $link instanceof OfferLinkRecord && $link->currency !== null
            ? mb_strtoupper($link->currency)
            : null;
        $differences = [];
        $feeDifferences = [];
        $dualDifferences = [];
        $payoutByCurrency = [];
        $statusCounts = [];
        $total = 0;
        $expectedConversions = 0;
        $expectedRevenue = 0;
        $hasLedgerLegs = false;

        $this->eachLegChunk($linkId, function (Collection $legs) use (
            $linkCurrency,
            &$feeDifferences,
            &$dualDifferences,
            &$payoutByCurrency,
            &$statusCounts,
            &$total,
            &$expectedConversions,
            &$expectedRevenue,
            &$hasLedgerLegs,
        ): void {
            $total += $legs->count();
            $expected = $this->expectedCounters($legs, $linkCurrency);
            $expectedConversions += $expected['conversions'];
            $expectedRevenue += $expected['revenue_minor'];
            $this->proveFeeLegs($legs, $feeDifferences);
            $dualLegs = [];

            foreach ($legs as $leg) {
                $status = $leg->status->value;
                $statusCounts[$status] = ($statusCounts[$status] ?? 0) + 1;

                if ($leg->payout_operator !== PayoutOperator::AffiliateLedger) {
                    continue;
                }

                $hasLedgerLegs = true;

                if ($leg->status !== LegStatus::Posted) {
                    continue;
                }

                if ($leg->parent_leg_id === null) {
                    $dualLegs[] = $leg;
                }

                if ($leg->parent_leg_id === null || $leg->adjustment_sequence !== null) {
                    $currency = mb_strtoupper((string) $leg->commission_currency);
                    $payoutByCurrency[$currency] ??= ['conversions' => 0, 'commission_minor' => 0];

                    if ($leg->parent_leg_id === null) {
                        $payoutByCurrency[$currency]['conversions']++;
                    }

                    $payoutByCurrency[$currency]['commission_minor'] += (int) $leg->payout_minor;
                }
            }

            if ($dualLegs !== [] && $this->ledger !== null) {
                $this->proveDualReporting($dualLegs, $dualDifferences);
            }
        });

        if ($link instanceof OfferLinkRecord) {
            if ($expectedConversions !== $link->conversions) {
                $differences[] = sprintf(
                    'conversion count differs: network %d vs legs %d',
                    $link->conversions,
                    $expectedConversions,
                );
            }

            if ($expectedRevenue !== $link->revenue) {
                $differences[] = sprintf(
                    'revenue cache differs: network %d vs legs %d',
                    $link->revenue,
                    $expectedRevenue,
                );
            }
        }

        $differences = [...$differences, ...$feeDifferences];

        if ($this->ledger !== null) {
            $this->proveMerchantPostings($linkId, $payoutByCurrency, $differences);
            $differences = [...$differences, ...$dualDifferences];
        } elseif ($hasLedgerLegs) {
            $differences[] = 'Selected Affiliate ledger payout operator is unavailable.';
        }

        return [
            'link_id' => $linkId,
            'match' => $differences === [],
            'network' => [
                'conversions' => $link instanceof OfferLinkRecord ? $link->conversions : 0,
                'revenue_minor' => $link instanceof OfferLinkRecord ? $link->revenue : 0,
                'currency' => $link instanceof OfferLinkRecord && $link->currency !== null ? mb_strtoupper($link->currency) : null,
            ],
            'legs' => [
                'total' => $total,
                'posted' => (int) ($statusCounts[LegStatus::Posted->value] ?? 0),
                'provisional' => (int) ($statusCounts[LegStatus::Provisional->value] ?? 0),
                'superseded' => (int) ($statusCounts[LegStatus::Superseded->value] ?? 0),
                'reversed' => (int) ($statusCounts[LegStatus::Reversed->value] ?? 0),
            ],
            'differences' => $differences,
        ];
    }

    /**
     * @return array{offer_id: string, match: bool, links: int, matched_links: int, differences: array<string, list<string>>}
     */
    public function reconcileOffer(string $offerId): array
    {
        $linkIds = $this->attribution->offerLinkIds($offerId);
        $differences = [];
        $matched = 0;

        foreach ($linkIds as $linkId) {
            $report = $this->reconcileLink($linkId);

            if ($report['match']) {
                $matched++;
            } else {
                $differences[$linkId] = $report['differences'];
            }
        }

        return [
            'offer_id' => $offerId,
            'match' => $differences === [],
            'links' => count($linkIds),
            'matched_links' => $matched,
            'differences' => $differences,
        ];
    }

    /**
     * @return array{conversions: int, revenue_minor: int}
     */
    public function computeCounters(string $linkId): array
    {
        $link = $this->attribution->findLinkByIdUnscoped($linkId);
        $linkCurrency = $link instanceof OfferLinkRecord && $link->currency !== null
            ? mb_strtoupper($link->currency)
            : null;
        $counters = ['conversions' => 0, 'revenue_minor' => 0];

        $this->eachLegChunk($linkId, function (Collection $legs) use (&$counters, $linkCurrency): void {
            $expected = $this->expectedCounters($legs, $linkCurrency);
            $counters['conversions'] += $expected['conversions'];
            $counters['revenue_minor'] += $expected['revenue_minor'];
        });

        $this->attribution->setLinkCounters($linkId, $counters['conversions'], $counters['revenue_minor']);

        return $counters;
    }

    /**
     * @param  Closure(Collection<int, NetworkConversionLeg>): void  $callback
     */
    private function eachLegChunk(string $linkId, Closure $callback): void
    {
        $lastId = null;

        while (true) {
            $query = NetworkConversionLeg::query()
                ->withoutGlobalScopes()
                ->where('link_id', $linkId)
                ->orderBy('id')
                ->limit(500);

            if ($lastId !== null) {
                $query->where('id', '>', $lastId);
            }

            /** @var Collection<int, NetworkConversionLeg> $legs */
            $legs = $query->get();

            if ($legs->isEmpty()) {
                return;
            }

            $callback($legs);
            $last = $legs->last();
            $lastId = (string) $last->getKey();

            if ($legs->count() < 500) {
                return;
            }
        }
    }

    /**
     * @param  Collection<int, NetworkConversionLeg>  $legs
     * @return array{conversions: int, revenue_minor: int}
     */
    private function expectedCounters(Collection $legs, ?string $linkCurrency): array
    {
        $conversions = 0;
        $revenue = 0;

        foreach ($legs as $leg) {
            if (is_array($leg->metadata) && isset($leg->metadata['reverses_id'])) {
                continue;
            }

            if ($leg->status === LegStatus::Reversed) {
                continue;
            }

            if ($leg->parent_leg_id === null) {
                $conversions++;
            }

            $legCurrency = $leg->revenue_currency !== null ? mb_strtoupper($leg->revenue_currency) : null;

            if ($linkCurrency === null || $legCurrency === null || $legCurrency === $linkCurrency) {
                $revenue += (int) $leg->revenue_minor;
            }
        }

        return ['conversions' => $conversions, 'revenue_minor' => $revenue];
    }

    /**
     * @param  Collection<int, NetworkConversionLeg>  $legs
     * @param  list<string>  $differences
     */
    private function proveFeeLegs(Collection $legs, array &$differences): void
    {
        foreach ($legs as $leg) {
            if ((int) $leg->commission_minor !== (int) $leg->payout_minor + (int) $leg->fee_minor) {
                $differences[] = sprintf(
                    'leg %s splits dirty: commission %d != payout %d + fee %d',
                    (string) $leg->getKey(),
                    (int) $leg->commission_minor,
                    (int) $leg->payout_minor,
                    (int) $leg->fee_minor,
                );
            }
        }
    }

    /**
     * @param  array<string, array{conversions: int, commission_minor: int}>  $payoutByCurrency
     * @param  list<string>  $differences
     */
    private function proveMerchantPostings(string $linkId, array $payoutByCurrency, array &$differences): void
    {
        if ($this->ledger === null) {
            return;
        }

        $rows = $this->ledger->rowsForLink($linkId);
        $byCurrency = [];

        foreach ($rows as $row) {
            $currency = mb_strtoupper((string) ($row['commission_currency'] ?? ''));
            $byCurrency[$currency] ??= ['conversions' => 0, 'commission_minor' => 0];
            if ($row['conversion_type'] === 'external') {
                $byCurrency[$currency]['conversions']++;
            }
            $byCurrency[$currency]['commission_minor'] += $row['commission_minor'];
        }

        $currencies = array_values(array_unique([...array_keys($byCurrency), ...array_keys($payoutByCurrency)]));
        sort($currencies);

        foreach ($currencies as $currency) {
            $expected = $payoutByCurrency[$currency] ?? ['conversions' => 0, 'commission_minor' => 0];
            $actual = $byCurrency[$currency] ?? ['conversions' => 0, 'commission_minor' => 0];

            if ($actual['conversions'] !== $expected['conversions']
                || $actual['commission_minor'] !== $expected['commission_minor']) {
                $differences[] = sprintf(
                    'merchant postings differ in %s: legs %d/%d vs postings %d/%d (count/payout)',
                    $currency,
                    $expected['conversions'],
                    $expected['commission_minor'],
                    $actual['conversions'],
                    $actual['commission_minor'],
                );
            }
        }
    }

    /**
     * @param  list<NetworkConversionLeg>  $postedLegs
     * @param  list<string>  $differences
     */
    private function proveDualReporting(array $postedLegs, array &$differences): void
    {
        if ($this->ledger === null || $postedLegs === []) {
            return;
        }

        $references = array_values(array_unique(array_map(
            static fn (NetworkConversionLeg $leg): string => (string) $leg->external_reference,
            $postedLegs,
        )));
        $postings = $this->postingsForReferences($references);

        foreach ($postedLegs as $leg) {
            $reference = (string) $leg->external_reference;
            $legPostings = $postings[$reference] ?? [];
            $origins = array_unique(array_map(
                static fn (array $row): string => (string) ($row['origin'] ?? '') . '|' . (string) ($row['source_ref'] ?? ''),
                array_filter($legPostings, static fn (array $row): bool => $row['event_type'] === $leg->event_type && ($row['origin'] !== 'marketplace' || $row['source_scope'] === null || $row['source_scope'] === $leg->site_id)),
            ));

            if (count($origins) > 1) {
                $differences[] = sprintf(
                    'dual reporting on %s: paid by %s',
                    $reference,
                    implode(', ', $origins),
                );
            }
        }
    }

    /**
     * @param  list<string>  $references
     * @return array<string, array<int, array{origin: string|null, source_scope: string|null, source_ref: string|null, commission_currency: string|null, commission_minor: int, event_type: string}>>
     */
    private function postingsForReferences(array $references): array
    {
        if ($this->ledger === null || $references === []) {
            return [];
        }

        if (method_exists($this->ledger, 'postingsForExternalReferences')) {
            $loader = Closure::fromCallable([$this->ledger, 'postingsForExternalReferences']);
            $batch = $loader($references);

            if (is_array($batch)) {
                $grouped = [];

                foreach ($references as $reference) {
                    $grouped[$reference] = $this->normalizePostingRows($batch[$reference] ?? []);
                }

                return $grouped;
            }
        }

        $grouped = [];

        foreach ($references as $reference) {
            $grouped[$reference] = $this->normalizePostingRows($this->ledger->postingsForExternalReference($reference));
        }

        return $grouped;
    }

    /**
     * @return list<array{origin: string|null, source_scope: string|null, source_ref: string|null, commission_currency: string|null, commission_minor: int, event_type: string}>
     */
    private function normalizePostingRows(mixed $rows): array
    {
        if (! is_array($rows)) {
            return [];
        }

        $normalized = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $eventType = $row['event_type'] ?? null;

            if (! is_string($eventType)) {
                continue;
            }

            $origin = $row['origin'] ?? null;
            $sourceScope = $row['source_scope'] ?? null;
            $sourceRef = $row['source_ref'] ?? null;
            $commissionCurrency = $row['commission_currency'] ?? null;

            $normalized[] = [
                'origin' => is_string($origin) ? $origin : null,
                'source_scope' => is_string($sourceScope) ? $sourceScope : null,
                'source_ref' => is_string($sourceRef) ? $sourceRef : null,
                'commission_currency' => is_string($commissionCurrency) ? $commissionCurrency : null,
                'commission_minor' => (int) ($row['commission_minor'] ?? 0),
                'event_type' => $eventType,
            ];
        }

        return $normalized;
    }
}
