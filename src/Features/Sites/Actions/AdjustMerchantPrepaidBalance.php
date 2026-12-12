<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Sites\Actions;

use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\CommerceSupport\Support\OwnerContext;
use InvalidArgumentException;
use RuntimeException;

final class AdjustMerchantPrepaidBalance
{
    public function execute(string $siteId, int $deltaMinor): int
    {
        return (new AffiliateSite)->getConnection()->transaction(function () use ($siteId, $deltaMinor): int {
            $site = AffiliateSite::query()
                ->withoutGlobalScopes()
                ->whereKey($siteId)
                ->lockForUpdate()
                ->firstOrFail();

            $record = $site->toRecord();
            $owner = OwnerContext::fromTypeAndIdOrFail($record->ownerType, $record->ownerId);

            return OwnerContext::withOwner($owner, function () use ($site, $deltaMinor): int {
                $balance = (int) ($site->prepaid_balance_minor ?? 0) + $deltaMinor;

                if ($balance < 0) {
                    throw new InvalidArgumentException('Merchant prepaid balance cannot be negative.');
                }

                if (! $site->update(['prepaid_balance_minor' => $balance])) {
                    throw new RuntimeException('Merchant prepaid balance update was cancelled.');
                }

                return $balance;
            });
        });
    }
}
