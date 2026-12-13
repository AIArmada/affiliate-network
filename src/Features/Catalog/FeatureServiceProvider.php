<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Catalog;

use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferNameQuery;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferSignalReader;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOfferCategory;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOfferCreative;
use AIArmada\AffiliateNetwork\Features\Catalog\Queries\EloquentCatalogApi;
use AIArmada\AffiliateNetwork\Features\Catalog\Queries\EloquentOfferNameQuery;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(CatalogApi::class, EloquentCatalogApi::class);
        $app->bind(OfferSignalReader::class, EloquentCatalogApi::class);
        $app->bind(OfferNameQuery::class, EloquentOfferNameQuery::class);

        config([
            'affiliate-network.models.offer' => AffiliateOffer::class,
            'affiliate-network.models.offer_category' => AffiliateOfferCategory::class,
            'affiliate-network.models.offer_creative' => AffiliateOfferCreative::class,
        ]);
    }
}
