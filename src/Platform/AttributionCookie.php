<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Platform;

use Illuminate\Support\Str;
use Throwable;

final class AttributionCookie
{
    /**
     * @return array{code: string, affiliate_id: string, offer_id: string, clicked_at: string, click_id: string|null, sub1: string|null, sub2: string|null, sub3: string|null}|null
     */
    public static function parse(?string $cookieValue): ?array
    {
        if ($cookieValue === null || $cookieValue === '') {
            return null;
        }

        try {
            $decrypted = decrypt($cookieValue);

            if (! is_string($decrypted)) {
                return null;
            }

            $data = json_decode($decrypted, true, 512, JSON_THROW_ON_ERROR);

            if (! is_array($data)
                || ! is_string($data['code'] ?? null) || $data['code'] === ''
                || ! is_string($data['affiliate_id'] ?? null) || $data['affiliate_id'] === ''
                || ! is_string($data['offer_id'] ?? null) || $data['offer_id'] === ''
                || ! is_string($data['clicked_at'] ?? null) || $data['clicked_at'] === ''
                || (isset($data['click_id']) && (! is_string($data['click_id']) || ! Str::isUuid($data['click_id'])))) {
                return null;
            }

            return [
                'code' => $data['code'],
                'affiliate_id' => $data['affiliate_id'],
                'offer_id' => $data['offer_id'],
                'clicked_at' => $data['clicked_at'],
                'click_id' => $data['click_id'] ?? null,
                'sub1' => is_string($data['sub1'] ?? null) ? $data['sub1'] : null,
                'sub2' => is_string($data['sub2'] ?? null) ? $data['sub2'] : null,
                'sub3' => is_string($data['sub3'] ?? null) ? $data['sub3'] : null,
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function encode(array $values): string
    {
        return encrypt(json_encode($values, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function sign(array $values): array
    {
        $values['signature'] = self::signature($values);

        return $values;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    public static function signature(array $snapshot): string
    {
        return hash_hmac('sha256', json_encode([
            (string) $snapshot['link_code'],
            (string) $snapshot['affiliate_id'],
            (string) $snapshot['offer_id'],
            (string) $snapshot['clicked_at'],
            (string) ($snapshot['site_id'] ?? ''),
            (string) ($snapshot['click_id'] ?? ''),
            (string) ($snapshot['sub1'] ?? ''),
            (string) ($snapshot['sub2'] ?? ''),
            (string) ($snapshot['sub3'] ?? ''),
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    public static function verify(array $snapshot): bool
    {
        $signature = $snapshot['signature'] ?? null;

        if (! is_string($signature)) {
            return false;
        }

        foreach (['link_code', 'affiliate_id', 'offer_id', 'clicked_at'] as $field) {
            if (! is_string($snapshot[$field] ?? null) || $snapshot[$field] === '') {
                return false;
            }
        }

        foreach (['site_id', 'click_id', 'sub1', 'sub2', 'sub3'] as $field) {
            if (isset($snapshot[$field]) && ! is_string($snapshot[$field])) {
                return false;
            }
        }

        return hash_equals(self::signature($snapshot), $signature);
    }
}
