<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Queries;

use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\ReserveConversionFunding;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantFundingReservation;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use Carbon\CarbonImmutable;

final readonly class MerchantFundingSummaryQuery
{
    public function __construct(private SitesApi $sites) {}

    /**
     * @return array<string, array{site_id: string, owner_type: string|null, owner_id: string|int|null, currency: string, prepaid_balance_minor: int|null, reserved_minor: int, consumed_minor: int, exposure_minor: int, exposure_limit_minor: int|null, unresolved_statements: int, overdue_minor: int, aging_minor: array<string, int>}>
     */
    public function execute(?CarbonImmutable $at = null): array
    {
        $at ??= CarbonImmutable::now();
        $sites = $this->sites->listAllUnscoped();
        $siteIds = array_map(static fn ($site): string => $site->id, $sites);
        $summaries = [];
        $currenciesBySite = [];
        $fundingCurrencies = [];

        foreach ($sites as $site) {
            $fundingCurrency = mb_strtoupper((string) ($site->budgetCurrency ?? config('affiliate-network.currency.default', 'MYR')));
            $fundingCurrencies[$site->id] = $fundingCurrency;
            $currenciesBySite[$site->id] = [$fundingCurrency => true];
        }

        $reservationTotals = [];
        $reservations = MerchantFundingReservation::query()->withoutOwnerScope()
            ->whereIn('site_id', $siteIds)
            ->selectRaw('site_id, currency, status, SUM(amount_minor) AS total_minor')
            ->groupBy('site_id', 'currency', 'status')
            ->get();

        foreach ($reservations as $row) {
            $siteId = (string) $row->site_id;
            $currency = (string) $row->currency;
            $key = $siteId . '|' . $currency;

            if (! isset($currenciesBySite[$siteId])) {
                $currenciesBySite[$siteId] = [];
            }

            $currenciesBySite[$siteId][$currency] = true;

            if (in_array($row->status, ['reserved', 'consumed'], true)) {
                $reservationTotals[$key][(string) $row->status] = (int) $row->getAttribute('total_minor');
            }
        }

        $legCurrencies = NetworkConversionLeg::query()->withoutGlobalScopes()
            ->whereIn('site_id', $siteIds)
            ->select('site_id', 'commission_currency')
            ->distinct()
            ->get();

        foreach ($legCurrencies as $row) {
            $siteId = (string) $row->site_id;
            $currency = (string) $row->commission_currency;

            if (! isset($currenciesBySite[$siteId])) {
                $currenciesBySite[$siteId] = [];
            }

            $currenciesBySite[$siteId][$currency] = true;
        }

        $statementCurrencies = MerchantStatement::query()->withoutGlobalScopes()
            ->whereIn('site_id', $siteIds)
            ->select('site_id', 'currency')
            ->distinct()
            ->get();

        foreach ($statementCurrencies as $row) {
            $siteId = (string) $row->site_id;
            $currency = (string) $row->currency;

            if (! isset($currenciesBySite[$siteId])) {
                $currenciesBySite[$siteId] = [];
            }

            $currenciesBySite[$siteId][$currency] = true;
        }

        $exposure = app(ReserveConversionFunding::class)->openExposureMinorBySiteAndCurrency($siteIds);
        $statementsByKey = [];

        foreach (MerchantStatement::query()->withoutGlobalScopes()
            ->whereIn('site_id', $siteIds)
            ->where('status', SettlementStatus::Issued->value)
            ->whereRaw('commission_minor > received_minor + credit_applied_minor')
            ->get() as $statement) {
            $key = (string) $statement->site_id . '|' . (string) $statement->currency;
            $statementsByKey[$key][] = $statement;
        }

        foreach ($sites as $site) {
            $fundingCurrency = $fundingCurrencies[$site->id];

            foreach (array_keys($currenciesBySite[$site->id]) as $currency) {
                $currency = (string) $currency;
                $key = $site->id . '|' . $currency;
                $statements = $statementsByKey[$key] ?? [];
                $overdue = 0;
                $aging = ['current' => 0, '1_30' => 0, '31_60' => 0, '61_90' => 0, '90_plus' => 0];

                foreach ($statements as $statement) {
                    $outstanding = max(0, $statement->commission_minor - $statement->received_minor - $statement->credit_applied_minor);

                    if ($statement->due_at === null || $statement->due_at->gte($at)) {
                        $aging['current'] += $outstanding;

                        continue;
                    }

                    $days = (int) $statement->due_at->diffInDays($at);
                    $overdue += $outstanding;
                    $bucket = match (true) {
                        $days <= 30 => '1_30',
                        $days <= 60 => '31_60',
                        $days <= 90 => '61_90',
                        default => '90_plus',
                    };
                    $aging[$bucket] += $outstanding;
                }

                $summaries[$key] = [
                    'site_id' => $site->id,
                    'owner_type' => $site->ownerType,
                    'owner_id' => $site->ownerId,
                    'currency' => $currency,
                    'prepaid_balance_minor' => $currency === $fundingCurrency ? $site->prepaidBalanceMinor : null,
                    'reserved_minor' => (int) ($reservationTotals[$key]['reserved'] ?? 0),
                    'consumed_minor' => (int) ($reservationTotals[$key]['consumed'] ?? 0),
                    'exposure_minor' => $exposure[$key] ?? 0,
                    'exposure_limit_minor' => $site->exposureLimitMinor,
                    'unresolved_statements' => count($statements),
                    'overdue_minor' => $overdue,
                    'aging_minor' => $aging,
                ];
            }
        }

        return $summaries;
    }
}
