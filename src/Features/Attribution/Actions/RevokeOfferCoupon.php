<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Attribution\Actions;

use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferCoupon;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use RuntimeException;

final class RevokeOfferCoupon
{
    public function execute(string $couponId): void
    {
        (new AffiliateOfferCoupon)->getConnection()->transaction(function () use ($couponId): void {
            $coupon = OwnerScopeOverride::withoutIncludeGlobal(static fn (): AffiliateOfferCoupon => AffiliateOfferCoupon::query()->whereKey($couponId)->lockForUpdate()->firstOrFail());

            if (! $coupon->is_active) {
                return;
            }

            if (! $coupon->forceFill(['is_active' => false])->save()) {
                throw new RuntimeException('Offer coupon revocation was cancelled.');
            }
        });
    }
}
