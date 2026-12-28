<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Catalog\Actions;

use AIArmada\AffiliateNetwork\Features\Attribution\Api\AttributionApi;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOfferCreative;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\EnrollmentApi;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use Illuminate\Database\Connection;
use LogicException;
use RuntimeException;

final class DeleteOfferDependents
{
    public function __construct(
        private readonly EnrollmentApi $enrollments,
        private readonly AttributionApi $attribution,
    ) {}

    public function execute(string $offerId, ?Connection $connection = null): void
    {
        $connection ??= (new AffiliateOffer)->getConnection();

        if ($connection !== (new AffiliateOfferCreative)->getConnection()) {
            throw new LogicException('Offer dependent deletion requires a shared database connection.');
        }

        $connection->transaction(function () use ($offerId): void {
            if (OwnerContext::isExplicitGlobal()) {
                AffiliateOffer::query()->withoutGlobalScopes()->whereKey($offerId)->lockForUpdate()->firstOrFail();
            } else {
                OwnerScopeOverride::withoutIncludeGlobal(static function () use ($offerId): void {
                    AffiliateOffer::query()->whereKey($offerId)->lockForUpdate()->firstOrFail();
                });
            }

            AffiliateOfferCreative::query()
                ->withoutGlobalScopes()
                ->where('offer_id', $offerId)
                ->get()
                ->each(static function (AffiliateOfferCreative $creative): void {
                    if (! $creative->delete()) {
                        throw new RuntimeException('Offer creative deletion was cancelled.');
                    }
                });

            $this->enrollments->deleteForOffer($offerId);
            $this->attribution->deleteForOffer($offerId);
        });
    }
}
