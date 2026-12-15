<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Platform;

use InvalidArgumentException;

final class LedgerSourceRef
{
    public const string COUPON_PREFIX = 'coupon:';

    public const string OFFER_PREFIX = 'offer:';

    public static function forLeg(?string $linkId, ?string $couponCode, string $offerId, ?string $siteId): string
    {
        if ($linkId !== null && $linkId !== '') {
            return $linkId;
        }

        if ($couponCode === null || mb_trim($couponCode) === '') {
            return self::OFFER_PREFIX . $offerId;
        }

        if ($siteId === null || $siteId === '') {
            throw new InvalidArgumentException('A coupon ledger reference requires its merchant site.');
        }

        return self::COUPON_PREFIX . $siteId . ':' . mb_strtoupper(mb_trim($couponCode));
    }
}
