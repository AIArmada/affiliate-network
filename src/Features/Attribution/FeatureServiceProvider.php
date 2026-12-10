<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Attribution;

use AIArmada\AffiliateNetwork\Contracts\AffiliateReferenceReader;
use AIArmada\AffiliateNetwork\Features\Attribution\Api\AttributionApi;
use AIArmada\AffiliateNetwork\Features\Attribution\EntryPoints\Listeners\IncrementNetworkLinkClicks;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferCoupon;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use AIArmada\AffiliateNetwork\Features\Attribution\Queries\EloquentAttributionApi;
use AIArmada\Links\Events\LinkClicked;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->tag([Queries\AttributionAffiliateReferences::class], AffiliateReferenceReader::class);
        $app->bind(AttributionApi::class, EloquentAttributionApi::class);

        config([
            'affiliate-network.models.offer_link' => AffiliateOfferLink::class,
            'affiliate-network.models.offer_coupon' => AffiliateOfferCoupon::class,
        ]);
    }

    public function boot(): void
    {
        $app = $this->app;

        Event::listen(LinkClicked::class, IncrementNetworkLinkClicks::class);
    }
}
