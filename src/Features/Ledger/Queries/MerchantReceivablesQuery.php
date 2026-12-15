<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Queries;

use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Features\Ledger\Api\MerchantReceivables;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;

final class MerchantReceivablesQuery implements MerchantReceivables
{
    /**
     * @return array{unbilled: array<string, array{site_id: string, currency: string, legs: int, commission_minor: int, fee_minor: int, payout_minor: int}>, outstanding: array<string, array{site_id: string, currency: string, statements: int, commission_minor: int, fee_minor: int, payout_minor: int, received_minor: int, credit_applied_minor: int, available_credit_minor: int, outstanding_minor: int}>}
     */
    public function execute(): array
    {
        return OwnerScopeOverride::withoutIncludeGlobal(fn (): array => $this->read());
    }

    /**
     * @return array{unbilled: array<string, array{site_id: string, currency: string, legs: int, commission_minor: int, fee_minor: int, payout_minor: int}>, outstanding: array<string, array{site_id: string, currency: string, statements: int, commission_minor: int, fee_minor: int, payout_minor: int, received_minor: int, credit_applied_minor: int, available_credit_minor: int, outstanding_minor: int}>}
     */
    private function read(): array
    {
        $unbilled = [];

        $rows = NetworkConversionLeg::query()
            ->withoutOwnerScope()
            ->whereHas('site')
            ->billable()
            ->whereNull('statement_id')
            ->selectRaw('site_id, commission_currency, COUNT(CASE WHEN parent_leg_id IS NULL THEN 1 END) as legs, SUM(COALESCE(statement_credit_commission_minor, commission_minor)) as commission_minor, SUM(COALESCE(statement_credit_fee_minor, fee_minor)) as fee_minor, SUM(COALESCE(statement_credit_payout_minor, payout_minor)) as payout_minor')
            ->groupBy('site_id', 'commission_currency')
            ->get();

        foreach ($rows as $row) {
            /** @var array{site_id: string, commission_currency: string, legs: int|string, commission_minor: int|string, fee_minor: int|string, payout_minor: int|string} $row */
            $key = (string) $row['site_id'] . '|' . mb_strtoupper((string) $row['commission_currency']);
            $unbilled[$key] = [
                'site_id' => (string) $row['site_id'],
                'currency' => mb_strtoupper((string) $row['commission_currency']),
                'legs' => (int) $row['legs'],
                'commission_minor' => (int) $row['commission_minor'],
                'fee_minor' => (int) $row['fee_minor'],
                'payout_minor' => (int) $row['payout_minor'],
            ];
        }

        $outstanding = [];

        $statements = MerchantStatement::query()
            ->whereHas('site')
            ->where('status', SettlementStatus::Issued)
            ->selectRaw('site_id, currency, COUNT(*) as statements, SUM(commission_minor) as commission_minor, SUM(fee_minor) as fee_minor, SUM(payout_minor) as payout_minor, SUM(received_minor) as received_minor, SUM(credit_applied_minor) as credit_applied_minor, SUM(GREATEST(0, -commission_minor - credit_allocated_minor)) as available_credit_minor, SUM(GREATEST(0, commission_minor - received_minor - credit_applied_minor)) as outstanding_minor')
            ->groupBy('site_id', 'currency')
            ->get();

        foreach ($statements as $row) {
            /** @var array{site_id: string, currency: string, statements: int|string, commission_minor: int|string, fee_minor: int|string, payout_minor: int|string, received_minor: int|string, credit_applied_minor: int|string, available_credit_minor: int|string, outstanding_minor: int|string} $row */
            $key = (string) $row['site_id'] . '|' . mb_strtoupper((string) $row['currency']);
            $outstanding[$key] = [
                'site_id' => (string) $row['site_id'],
                'currency' => mb_strtoupper((string) $row['currency']),
                'statements' => (int) $row['statements'],
                'received_minor' => (int) $row['received_minor'],
                'credit_applied_minor' => (int) $row['credit_applied_minor'],
                'available_credit_minor' => (int) $row['available_credit_minor'],
                'outstanding_minor' => (int) $row['outstanding_minor'],
                'commission_minor' => (int) $row['commission_minor'],
                'fee_minor' => (int) $row['fee_minor'],
                'payout_minor' => (int) $row['payout_minor'],
            ];
        }

        return ['unbilled' => $unbilled, 'outstanding' => $outstanding];
    }
}
