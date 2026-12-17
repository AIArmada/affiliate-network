<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Enrollment\Actions;

use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferAgreement;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferApplication;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferInvitation;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use LogicException;

final class DeleteOfferEnrollments
{
    public function execute(string $offerId): void
    {
        $connection = (new AffiliateOffer)->getConnection();

        foreach ([AffiliateOfferApplication::class, AffiliateOfferInvitation::class, AffiliateOfferAgreement::class] as $model) {
            if ((new $model)->getConnection() !== $connection) {
                throw new LogicException('Offer enrollment deletion requires a shared database connection.');
            }
        }

        $connection->transaction(function () use ($offerId): void {
            OwnerScopeOverride::withoutIncludeGlobal(static function () use ($offerId): void {
                AffiliateOffer::query()->whereKey($offerId)->lockForUpdate()->firstOrFail();
            });

            if (AffiliateOfferAgreement::query()->withoutGlobalScopes()->where('offer_id', $offerId)->whereNotNull('accepted_at')->exists()) {
                throw new LogicException('Offer enrollment deletion cannot erase accepted commercial agreements.');
            }

            AffiliateOfferApplication::query()
                ->withoutGlobalScopes()
                ->where('offer_id', $offerId)
                ->delete();

            AffiliateOfferInvitation::query()
                ->withoutGlobalScopes()
                ->where('offer_id', $offerId)
                ->delete();

            AffiliateOfferAgreement::query()
                ->withoutGlobalScopes()
                ->where('offer_id', $offerId)
                ->delete();
        });
    }
}
