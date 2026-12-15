<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use InvalidArgumentException;
use LogicException;

final class VoidMerchantStatement
{
    public function execute(string $statementId): MerchantStatement
    {
        $connection = (new MerchantStatement)->getConnection();

        if ($connection !== (new NetworkConversionLeg)->getConnection()) {
            throw new LogicException('Merchant statement operations require a shared database connection.');
        }

        return $connection->transaction(function () use ($statementId): MerchantStatement {
            $statement = MerchantStatement::ownerScopeConfig()->enabled
                ? OwnerWriteGuard::findOrFailForOwner(MerchantStatement::class, $statementId, lockForUpdate: true)
                : MerchantStatement::query()->whereKey($statementId)->lockForUpdate()->firstOrFail();

            if (in_array($statement->status, [SettlementStatus::Paid, SettlementStatus::CreditSettled, SettlementStatus::Void], true)) {
                throw new InvalidArgumentException('Paid or void statements cannot be voided.');
            }

            if ($statement->received_minor !== 0 || $statement->payments()->withoutOwnerScope()->exists()) {
                throw new InvalidArgumentException('A statement with verified payments cannot be voided.');
            }

            if ($statement->credit_applied_minor !== 0 || $statement->credit_allocated_minor !== 0
                || $statement->appliedCredits()->withoutOwnerScope()->exists() || $statement->allocatedCredits()->withoutOwnerScope()->exists()) {
                throw new InvalidArgumentException('A statement with allocated credits cannot be voided.');
            }

            NetworkConversionLeg::query()
                ->withoutGlobalScopes()
                ->where('statement_id', $statement->getKey())
                ->where('site_id', $statement->site_id)
                ->update(['statement_id' => null]);

            if (! $statement->forceFill(['status' => SettlementStatus::Void])->save()) {
                throw new LogicException('Merchant statement void was cancelled.');
            }

            return $statement;
        }, attempts: 3);
    }
}
