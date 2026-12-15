<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Attribution;

use AIArmada\AffiliateNetwork\Contracts\AffiliateReferenceReader;
use AIArmada\AffiliateNetwork\Features\Attribution\Api\AttributionApi;
use AIArmada\AffiliateNetwork\Features\Attribution\EntryPoints\Http\Middleware\TrackNetworkLinkCookie;
use AIArmada\AffiliateNetwork\Features\Attribution\EntryPoints\Listeners\SynchronizeNetworkLinkClicks;
use AIArmada\AffiliateNetwork\Features\Attribution\Extensions\OfferLinkGate;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferCoupon;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use AIArmada\AffiliateNetwork\Features\Attribution\Queries\EloquentAttributionApi;
use AIArmada\Links\Contracts\LinkGateInterface;
use AIArmada\Links\Events\LinkClicked;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->tag([Queries\AttributionAffiliateReferences::class], AffiliateReferenceReader::class);
        $app->bind(AttributionApi::class, EloquentAttributionApi::class);
        $app->tag([OfferLinkGate::class], LinkGateInterface::class);

        config([
            'affiliate-network.models.offer_link' => AffiliateOfferLink::class,
            'affiliate-network.models.offer_coupon' => AffiliateOfferCoupon::class,
        ]);
    }

    public function boot(): void
    {
        Event::listen(LinkClicked::class, SynchronizeNetworkLinkClicks::class);

        if (config('affiliate-network.checkout.enabled', false)) {
            $this->registerCookieMiddleware();
        }
    }

    private function registerCookieMiddleware(): void
    {
        $middlewareGroup = (string) config('affiliate-network.checkout.middleware_group', 'web');

        /** @var Kernel $kernel */
        $kernel = $this->app->make(Kernel::class);
        $kernel->appendMiddlewareToGroup($middlewareGroup, TrackNetworkLinkCookie::class);
    }
}
