<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Sites\Queries;

use AIArmada\AffiliateNetwork\Data\SiteStatus;
use AIArmada\AffiliateNetwork\Data\SiteSyncStatus;
use AIArmada\AffiliateNetwork\Features\Sites\Actions\AdjustMerchantPrepaidBalance;
use AIArmada\AffiliateNetwork\Features\Sites\Actions\RecordSiteSyncStatus;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SiteRecord;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use LogicException;
use RuntimeException;

final class EloquentSitesApi implements SitesApi
{
    public function __construct(
        private readonly SiteLookupQuery $lookup,
        private readonly RecordSiteSyncStatus $recordSyncStatus,
        private readonly AdjustMerchantPrepaidBalance $adjustPrepaidBalance,
    ) {}

    public function findById(string $siteId): ?SiteRecord
    {
        return $this->lookup->findById($siteId)?->toRecord();
    }

    public function findByIdUnscoped(string $siteId): ?SiteRecord
    {
        return $this->lookup->findByIdUnscoped($siteId)?->toRecord();
    }

    public function lockSiteUnscoped(string $siteId, int $connectionId): ?SiteRecord
    {
        $query = $this->lookup->siteModel()::query()->withoutGlobalScopes();
        $connection = $query->getConnection();

        if (spl_object_id($connection) !== $connectionId || $connection->transactionLevel() === 0) {
            throw new LogicException('Site locking requires the conversion transaction connection.');
        }

        return $query->whereKey($siteId)->lockForUpdate()->first()?->toRecord();
    }

    public function findByIdOrDomainUnscoped(string $identifier): ?SiteRecord
    {
        return $this->lookup->findByIdOrDomainUnscoped($identifier)?->toRecord();
    }

    public function isVerified(string $siteId): bool
    {
        return $this->lookup->findByIdUnscoped($siteId)?->isVerified() ?? false;
    }

    public function matchesCatalogToken(string $siteId, ?string $token): bool
    {
        return $this->lookup->findByIdUnscoped($siteId)?->matchesCatalogToken($token) ?? false;
    }

    public function recordSyncStatus(string $siteId, SiteSyncStatus $status, bool $siteWide = true): void
    {
        $this->recordSyncStatus->execute($siteId, $status, $siteWide);
    }

    public function beginSyncGeneration(string $siteId): int
    {
        return (new AffiliateSite)->getConnection()->transaction(function () use ($siteId): int {
            $site = AffiliateSite::query()->withoutGlobalScopes()->whereKey($siteId)->lockForUpdate()->firstOrFail();
            $generation = (int) $site->sync_generation + 1;

            if (! $site->forceFill(['sync_generation' => $generation])->save()) {
                throw new RuntimeException('Catalog sync generation persistence was cancelled.');
            }

            return $generation;
        });
    }

    public function assertSyncGeneration(string $siteId, int $generation, int $connectionIdentity): void
    {
        $query = AffiliateSite::query()->withoutGlobalScopes();
        $connection = $query->getConnection();

        if (spl_object_id($connection) !== $connectionIdentity || $connection->transactionLevel() === 0) {
            throw new RuntimeException('Catalog sync fencing requires a shared active transaction.');
        }

        $current = $query->whereKey($siteId)->lockForUpdate()->firstOrFail();

        if ((int) $current->sync_generation !== $generation) {
            throw new RuntimeException('Stale catalog snapshot superseded by a newer sync generation.');
        }
    }

    public function adjustPrepaidBalance(string $siteId, int $deltaMinor): int
    {
        return $this->adjustPrepaidBalance->execute($siteId, $deltaMinor);
    }

    public function setFundingCurrency(string $siteId, string $currency): void
    {
        AffiliateSite::query()->withoutGlobalScopes()->whereKey($siteId)->update(['budget_currency' => mb_strtoupper($currency)]);
    }

    /** @return list<SiteRecord> */
    public function listAllUnscoped(): array
    {
        return array_values(AffiliateSite::query()->withoutGlobalScopes()->orderBy('id')->get()->map(static fn (AffiliateSite $site): SiteRecord => $site->toRecord())->all());
    }

    public function countVerifiedSitesUnscoped(): int
    {
        return $this->lookup->siteModel()::query()->withoutOwnerScope()->where('status', SiteStatus::Verified)->count();
    }
}
