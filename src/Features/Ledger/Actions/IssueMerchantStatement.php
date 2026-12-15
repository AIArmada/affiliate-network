<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Events\MerchantStatementIssued;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Carbon\CarbonImmutable;
use RuntimeException;

final class IssueMerchantStatement
{
    public function execute(string $statementId): MerchantStatement
    {
        [$statement, $issued] = (new MerchantStatement)->getConnection()->transaction(function () use ($statementId): array {
            $statement = MerchantStatement::ownerScopeConfig()->enabled
                ? OwnerWriteGuard::findOrFailForOwner(MerchantStatement::class, $statementId, lockForUpdate: true)
                : MerchantStatement::query()->whereKey($statementId)->lockForUpdate()->firstOrFail();

            if ($statement->status !== SettlementStatus::Draft) {
                return [$statement, false];
            }

            $issuedAt = CarbonImmutable::now();
            $dueDays = max(0, (int) config('affiliate-network.statements.due_days', 30));

            if (! $statement->forceFill([
                'status' => SettlementStatus::Issued,
                'issued_at' => $issuedAt,
                'due_at' => $issuedAt->addDays($dueDays),
            ])->save()) {
                throw new RuntimeException('Merchant statement issuance was cancelled.');
            }

            return [$statement, true];
        });

        if ($issued) {
            event(new MerchantStatementIssued($statement->toSummary()));
        }

        return $statement;
    }

    public function assertIssuable(MerchantStatement $statement): void
    {
        if ($statement->status !== SettlementStatus::Draft) {
            throw new RuntimeException('Only draft statements can be issued.');
        }
    }
}
