<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Sites\Actions;

use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\AffiliateNetwork\Platform\RelatedModelResolver;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use Illuminate\Database\Connection;
use LogicException;

final class DeleteSiteDependents
{
    public function execute(string $siteId, ?Connection $connection = null): void
    {
        $connection ??= (new AffiliateSite)->getConnection();
        $offerClass = RelatedModelResolver::resolve('offer');

        if ((new AffiliateSite)->getConnection() !== $connection || (new $offerClass)->getConnection() !== $connection) {
            throw new LogicException('Site offer deletion requires a shared database connection.');
        }

        $connection->transaction(function () use ($siteId): void {
            if (OwnerContext::isExplicitGlobal()) {
                AffiliateSite::query()->withoutGlobalScopes()->whereKey($siteId)->lockForUpdate()->firstOrFail();
            } else {
                OwnerScopeOverride::withoutIncludeGlobal(static function () use ($siteId): void {
                    AffiliateSite::query()->whereKey($siteId)->lockForUpdate()->firstOrFail();
                });
            }

            app(CatalogApi::class)->deleteOffersForSite($siteId);
        });
    }
}
