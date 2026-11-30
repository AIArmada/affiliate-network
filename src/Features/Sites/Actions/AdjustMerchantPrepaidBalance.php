<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Sites\Actions;

use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final class AdjustMerchantPrepaidBalance
{
    public function execute(string $siteId, int $deltaMinor): int
    {
        $preview = AffiliateSite::query()
            ->withoutGlobalScopes()
            ->whereKey($siteId)
            ->firstOrFail();

        $owner = $this->ownerFor($preview);

        return OwnerContext::withOwner($owner, fn (): int => $this->adjust($siteId, $deltaMinor));
    }

    private function adjust(string $siteId, int $deltaMinor): int
    {
        return (new AffiliateSite)->getConnection()->transaction(function () use ($siteId, $deltaMinor): int {
            $site = AffiliateSite::query()
                ->withoutGlobalScopes()
                ->whereKey($siteId)
                ->lockForUpdate()
                ->firstOrFail();

            $balance = (int) ($site->prepaid_balance_minor ?? 0) + $deltaMinor;

            if ($balance < 0) {
                throw new InvalidArgumentException('Merchant prepaid balance cannot be negative.');
            }

            $site->update(['prepaid_balance_minor' => $balance]);

            return $balance;
        });
    }

    private function ownerFor(AffiliateSite $site): ?Model
    {
        return OwnerContext::fromTypeAndIdOrFail($site->owner_type, $site->owner_id);
    }
}
