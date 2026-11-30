<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Platform;

final class QueryParameters
{
    /**
     * Parse a query string into string parameters.
     *
     * @return array<string, string>
     */
    public static function parse(mixed $query): array
    {
        if (! is_string($query) || $query === '') {
            return [];
        }

        $params = [];
        parse_str($query, $params);

        $result = [];

        foreach ($params as $key => $value) {
            if (is_string($key) && is_string($value) && $value !== '') {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
