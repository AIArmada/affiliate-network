<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Sites\Actions;

use AIArmada\AffiliateNetwork\Data\SiteSyncStatus;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use Carbon\CarbonImmutable;

final class RecordSiteSyncStatus
{
    public function execute(string $siteId, SiteSyncStatus $status, bool $siteWide = true): void
    {
        $now = CarbonImmutable::now();
        $values = [
            'sync_status' => $status,
            'last_synced_at' => $now,
        ];

        if ($status === SiteSyncStatus::Ok && $siteWide) {
            $values['last_successful_sync_at'] = $now;
        }

        AffiliateSite::query()
            ->withoutGlobalScopes()
            ->whereKey($siteId)
            ->update($values);
    }
}
