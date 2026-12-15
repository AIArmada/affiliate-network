<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Attribution\Actions;

use AIArmada\AffiliateNetwork\Contracts\ManagedPromotionCodes;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferCoupon;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use RuntimeException;

final class RevokeOfferCoupon
{
    public function execute(string $couponId): void
    {
        (new AffiliateOfferCoupon)->getConnection()->transaction(function () use ($couponId): void {
            $coupon = OwnerScopeOverride::withoutIncludeGlobal(static fn (): AffiliateOfferCoupon => AffiliateOfferCoupon::query()->whereKey($couponId)->lockForUpdate()->firstOrFail());

            if ($coupon->canonical_promotion_code_id !== null) {
                if ($coupon->canonical_program_id === null || ! app()->bound(ManagedPromotionCodes::class)) {
                    throw new RuntimeException('Managed promotion identity or integration is unavailable.');
                }

                app(ManagedPromotionCodes::class)->revoke($coupon->canonical_promotion_code_id, $coupon->affiliate_id, $coupon->canonical_program_id, $coupon->site_id, spl_object_id($coupon->getConnection()));
            }

            if (! $coupon->is_active) {
                return;
            }

            if (! $coupon->forceFill(['is_active' => false])->save()) {
                throw new RuntimeException('Offer coupon revocation was cancelled.');
            }
        });
    }
}
