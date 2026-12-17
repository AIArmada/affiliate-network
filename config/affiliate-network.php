<?php

declare(strict_types=1);

$tablePrefix = 'affiliate_network_';
$tables = [
    'sites' => $tablePrefix . 'sites',
    'offers' => $tablePrefix . 'offers',
    'offer_categories' => $tablePrefix . 'offer_categories',
    'offer_creatives' => $tablePrefix . 'offer_creatives',
    'offer_applications' => $tablePrefix . 'offer_applications',
    'offer_invitations' => $tablePrefix . 'offer_invitations',
    'offer_agreements' => $tablePrefix . 'offer_agreements',
    'offer_coupons' => $tablePrefix . 'offer_coupons',
    'offer_links' => $tablePrefix . 'offer_links',
    'conversion_legs' => $tablePrefix . 'conversion_legs',
    'creator_postbacks' => $tablePrefix . 'creator_postbacks',
    'postback_deliveries' => $tablePrefix . 'postback_deliveries',
    'merchant_statements' => $tablePrefix . 'merchant_statements',
    'merchant_payments' => $tablePrefix . 'merchant_payments',
    'merchant_credit_allocations' => $tablePrefix . 'merchant_credit_allocations',
    'creator_payments' => $tablePrefix . 'creator_payments',
    'merchant_funding_movements' => $tablePrefix . 'merchant_funding_movements',
    'merchant_funding_reservations' => $tablePrefix . 'merchant_funding_reservations',
    'integration_health_signals' => $tablePrefix . 'integration_health_signals',
];

return [
    'database' => [
        'table_prefix' => $tablePrefix,
        'tables' => $tables,
    ],

    'owner' => [
        'enabled' => env('AFFILIATE_NETWORK_OWNER_ENABLED'),
        'include_global' => env('AFFILIATE_NETWORK_OWNER_INCLUDE_GLOBAL'),
        'auto_assign_on_create' => env('AFFILIATE_NETWORK_OWNER_AUTO_ASSIGN_ON_CREATE'),
    ],

    'currency' => [
        'default' => env('AFFILIATE_NETWORK_DEFAULT_CURRENCY', 'MYR'),
    ],

    'fees' => [
        'default_bp' => env('AFFILIATE_NETWORK_FEE_BP', 0),
    ],

    'locking' => [
        'default_days' => env('AFFILIATE_NETWORK_LOCKING_DAYS', 0),
    ],

    'statements' => [
        'due_days' => env('AFFILIATE_NETWORK_STATEMENT_DUE_DAYS', 30),
    ],

    'notifications' => [
        'enabled' => env('AFFILIATE_NETWORK_NOTIFICATIONS_ENABLED', true),
    ],

    'funding' => [
        'block_new_commitments_when_overdue' => env('AFFILIATE_NETWORK_BLOCK_NEW_COMMITMENTS_WHEN_OVERDUE', true),
        'low_balance_threshold_minor' => env('AFFILIATE_NETWORK_LOW_BALANCE_THRESHOLD_MINOR', 0),
    ],

    'health' => [
        'failure_threshold' => env('AFFILIATE_NETWORK_HEALTH_FAILURE_THRESHOLD', 3),
        'inactivity_hours' => env('AFFILIATE_NETWORK_HEALTH_INACTIVITY_HOURS', 168),
    ],

    'applications' => [
        'auto_approve' => env('AFFILIATE_NETWORK_APPLICATIONS_AUTO_APPROVE', false),
        'cooldown_days' => env('AFFILIATE_NETWORK_APPLICATIONS_COOLDOWN_DAYS', 7),
    ],

    'links' => [
        'default_style' => 'short',
        'parameter' => env('AFFILIATE_NETWORK_LINK_PARAM', 'anl'),
        'default_fallback_url' => env('AFFILIATE_NETWORK_DEFAULT_FALLBACK_URL'),
    ],

    'cookies' => [
        'enabled' => env('AFFILIATE_NETWORK_COOKIE_ENABLED', true),
        'name' => env('AFFILIATE_NETWORK_COOKIE_NAME', 'affiliate_network_link'),
        'query_parameters' => ['anl'],
        'ttl_minutes' => env('AFFILIATE_NETWORK_COOKIE_LIFETIME', 60 * 24 * 30),
        'path' => env('AFFILIATE_NETWORK_COOKIE_PATH', '/'),
        'domain' => env('AFFILIATE_NETWORK_COOKIE_DOMAIN'),
        'secure' => env('AFFILIATE_NETWORK_COOKIE_SECURE', true),
        'http_only' => env('AFFILIATE_NETWORK_COOKIE_HTTP_ONLY', true),
        'same_site' => env('AFFILIATE_NETWORK_COOKIE_SAMESITE', 'lax'),
        'respect_dnt' => env('AFFILIATE_NETWORK_COOKIE_RESPECT_DNT', false),
    ],

    'integrations' => [
        'affiliates' => [
            'enabled' => false,
        ],
    ],

    'checkout' => [
        'enabled' => env('AFFILIATE_NETWORK_CHECKOUT_ENABLED', false),
        'middleware_group' => env('AFFILIATE_NETWORK_MIDDLEWARE_GROUP', 'web'),
        'listen_for_orders' => env('AFFILIATE_NETWORK_LISTEN_ORDERS', true),
        'attribution_window_hours' => env('AFFILIATE_NETWORK_ATTRIBUTION_WINDOW_HOURS', 720),
    ],

    'sync' => [
        'enabled' => env('AFFILIATE_NETWORK_SYNC_ENABLED', true),
        'max_subjects' => env('AFFILIATE_NETWORK_SYNC_MAX_SUBJECTS', 500),
        'max_programs' => env('AFFILIATE_NETWORK_SYNC_MAX_PROGRAMS', 100),
        'max_pages' => env('AFFILIATE_NETWORK_SYNC_MAX_PAGES', 100),
        'page_size' => env('AFFILIATE_NETWORK_SYNC_PAGE_SIZE', 100),
        'stale_after_hours' => env('AFFILIATE_NETWORK_SYNC_STALE_AFTER_HOURS', 48),
        'verify_destinations' => env('AFFILIATE_NETWORK_SYNC_VERIFY_DESTINATIONS', true),
    ],

    'postbacks' => [
        'enabled' => env('AFFILIATE_NETWORK_POSTBACKS_ENABLED', false),
        'prefix' => env('AFFILIATE_NETWORK_POSTBACKS_PREFIX', 'api/affiliate-network'),
        'middleware' => ['api', 'throttle:60,1'],
    ],

    'creator_postbacks' => [
        'enabled' => env('AFFILIATE_NETWORK_CREATOR_POSTBACKS_ENABLED', true),
        'queue' => env('AFFILIATE_NETWORK_CREATOR_POSTBACKS_QUEUE'),
        'max_attempts' => 3,
        'backoff_seconds' => [10, 60, 300],
    ],

    'http' => [
        'connect_timeout_seconds' => 3,
        'timeout_seconds' => 5,
        'retries' => 1,
        'retry_sleep_ms' => 150,
        'max_response_bytes' => 1024 * 1024,
    ],

];
