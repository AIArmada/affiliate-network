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
        $summaries = [];

        foreach ($this->sites->listAllUnscoped() as $site) {
            $fundingCurrency = mb_strtoupper((string) ($site->budgetCurrency ?? config('affiliate-network.currency.default', 'MYR')));
            $currencies = array_unique([
                $fundingCurrency,
                ...MerchantFundingReservation::query()->withoutOwnerScope()->where('site_id', $site->id)->distinct()->pluck('currency')->all(),
                ...NetworkConversionLeg::query()->withoutGlobalScopes()->where('site_id', $site->id)->distinct()->pluck('commission_currency')->all(),
                ...MerchantStatement::query()->withoutGlobalScopes()->where('site_id', $site->id)->distinct()->pluck('currency')->all(),
            ]);

            foreach ($currencies as $currency) {
                $key = $site->id . '|' . $currency;
                $reserved = (int) MerchantFundingReservation::query()->withoutOwnerScope()
                    ->where('site_id', $site->id)->where('currency', $currency)->where('status', 'reserved')->sum('amount_minor');
                $consumed = (int) MerchantFundingReservation::query()->withoutOwnerScope()
                    ->where('site_id', $site->id)->where('currency', $currency)->where('status', 'consumed')->sum('amount_minor');
                $exposure = app(ReserveConversionFunding::class)->openExposureMinor($site->id, $currency);
                $statements = MerchantStatement::query()->withoutGlobalScopes()
                    ->where('site_id', $site->id)->where('currency', $currency)->where('status', SettlementStatus::Issued->value)
                    ->whereRaw('commission_minor > received_minor + credit_applied_minor')->get();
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
                    'reserved_minor' => $reserved,
                    'consumed_minor' => $consumed,
                    'exposure_minor' => $exposure,
                    'exposure_limit_minor' => $site->exposureLimitMinor,
                    'unresolved_statements' => $statements->count(),
                    'overdue_minor' => $overdue,
                    'aging_minor' => $aging,
                ];
            }
        }

        return $summaries;
    }
}
