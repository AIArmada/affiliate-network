<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Attribution\Actions;

use AIArmada\AffiliateNetwork\Contracts\ManagedPromotionCodes;
use AIArmada\AffiliateNetwork\Contracts\ManagedPromotionLinks;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferCoupon;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\Links\Actions\DeleteLinkForSubject;
use AIArmada\Links\Models\Link;
use LogicException;

final class DeleteOfferLinks
{
    public function execute(string $offerId): void
    {
        $connection = (new AffiliateOfferLink)->getConnection();

        if ($connection !== (new AffiliateOffer)->getConnection() || $connection !== (new Link)->getConnection() || $connection !== (new AffiliateOfferCoupon)->getConnection()) {
            throw new LogicException('Offer link deletion requires a shared database connection.');
        }

        $connection->transaction(function () use ($offerId): void {
            OwnerScopeOverride::withoutIncludeGlobal(static function () use ($offerId): void {
                AffiliateOffer::query()->whereKey($offerId)->lockForUpdate()->firstOrFail();
            });

            $this->deleteForOffer($offerId);
        });
    }

    private function deleteForOffer(string $offerId): void
    {
        $links = AffiliateOfferLink::query()
            ->withoutGlobalScopes()
            ->where('offer_id', $offerId)
            ->whereNotNull('link_id')
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'link_id', 'canonical_tracking_link_id']);

        $trackedLinks = Link::query()
            ->withoutOwnerScope()
            ->whereIn('id', $links->pluck('link_id')->unique()->values())
            ->lockForUpdate()
            ->get(['id', 'owner_type', 'owner_id', 'subject_id'])
            ->keyBy(static fn (Link $link): string => (string) $link->getKey());

        AffiliateOfferLink::query()
            ->withoutGlobalScopes()
            ->where('offer_id', $offerId)
            ->delete();

        $coupons = AffiliateOfferCoupon::query()->withoutGlobalScopes()
            ->where('offer_id', $offerId)->lockForUpdate()->get();

        foreach ($coupons as $coupon) {
            if ($coupon->canonical_promotion_code_id !== null) {
                if ($coupon->canonical_program_id === null || ! app()->bound(ManagedPromotionCodes::class)) {
                    throw new LogicException('Managed promotion identity or integration is unavailable.');
                }

                app(ManagedPromotionCodes::class)->revoke($coupon->canonical_promotion_code_id, $coupon->affiliate_id, $coupon->canonical_program_id, $coupon->site_id, spl_object_id($coupon->getConnection()));
            }
        }

        AffiliateOfferCoupon::query()->withoutGlobalScopes()->where('offer_id', $offerId)->delete();

        $delete = app(DeleteLinkForSubject::class);
        $subjectType = (new AffiliateOfferLink)->getMorphClass();

        foreach ($links as $link) {
            $tracked = $trackedLinks->get((string) $link->link_id);

            if (! $tracked instanceof Link) {
                continue;
            }

            if ($link->canonical_tracking_link_id !== null && ($tracked->subject_id !== $link->canonical_tracking_link_id || ! app()->bound(ManagedPromotionLinks::class))) {
                throw new LogicException('Managed offer link identity or integration is unavailable.');
            }

            $deleteLink = $link->canonical_tracking_link_id !== null
                ? static fn (): bool => app(ManagedPromotionLinks::class)->delete((string) $link->canonical_tracking_link_id)
                : static fn (): bool => $delete->handle((string) $link->link_id, $subjectType, (string) $link->getKey());
            $owner = OwnerContext::fromTypeAndIdOrFail($tracked->owner_type, $tracked->owner_id);
            $deleted = OwnerContext::withOwner($owner, $deleteLink);

            if (! $deleted) {
                throw new LogicException('The tracked offer link could not be deleted.');
            }
        }
    }
}
