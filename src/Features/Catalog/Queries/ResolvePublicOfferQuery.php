<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Catalog\Queries;

use AIArmada\AffiliateNetwork\Data\OfferStatus;
use AIArmada\AffiliateNetwork\Data\OfferVisibility;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use Carbon\CarbonImmutable;

final class ResolvePublicOfferQuery
{
    public function find(string $offerId): ?AffiliateOffer
    {
        $now = CarbonImmutable::now();

        return AffiliateOffer::query()
            ->withoutGlobalScopes()
            ->whereKey($offerId)
            ->where('status', OfferStatus::Published)
            ->where('visibility', OfferVisibility::Public)
            ->whereSiteVerified()
            ->where('published_at', '<=', $now)
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>=', $now))
            ->where(fn ($query) => $query->whereNull('archived_at')->orWhere('archived_at', '>=', $now))
            ->first();
    }
}
