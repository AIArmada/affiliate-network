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

    /** @return array{link_id: string|null, coupon_code: string|null, site_id: string|null, offer_id: string|null} */
    public static function parse(string $sourceRef): array
    {
        if (str_starts_with($sourceRef, self::COUPON_PREFIX)) {
            $parts = explode(':', $sourceRef, 3);

            return [
                'link_id' => null,
                'coupon_code' => isset($parts[2]) && $parts[2] !== '' ? mb_strtoupper($parts[2]) : null,
                'site_id' => isset($parts[1]) && $parts[1] !== '' ? $parts[1] : null,
                'offer_id' => null,
            ];
        }

        if (str_starts_with($sourceRef, self::OFFER_PREFIX)) {
            $offerId = mb_substr($sourceRef, mb_strlen(self::OFFER_PREFIX));

            return ['link_id' => null, 'coupon_code' => null, 'site_id' => null, 'offer_id' => $offerId !== '' ? $offerId : null];
        }

        return ['link_id' => $sourceRef !== '' ? $sourceRef : null, 'coupon_code' => null, 'site_id' => null, 'offer_id' => null];
    }
}
