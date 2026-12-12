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

            if (in_array($statement->status, [SettlementStatus::Paid, SettlementStatus::Void], true)) {
                throw new InvalidArgumentException('Paid or void statements cannot be voided.');
            }

            NetworkConversionLeg::query()
                ->withoutGlobalScopes()
                ->where('statement_id', $statement->getKey())
                ->where('site_id', $statement->site_id)
                ->update(['statement_id' => null]);

            $statement->forceFill(['status' => SettlementStatus::Void])->save();

            return $statement;
        });
    }
}
