<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Queries;

use AIArmada\AffiliateNetwork\Features\Ledger\Models\IntegrationHealthSignal;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

final class IntegrationHealthQuery
{
    /**
     * @return array{site_id: string, last_check_at: string|null, last_check_status: string|null, last_success_at: string|null, last_self_test_at: string|null, last_test_event_at: string|null, last_genuine_activity_at: string|null, last_activity_at: string|null, recent_failure_count: int, inactive: bool, inactive_reason: string|null}
     */
    public function forSite(string $siteId, ?CarbonImmutable $at = null): array
    {
        if (app(SitesApi::class)->findById($siteId) === null) {
            throw new InvalidArgumentException('Integration health requires an accessible merchant site.');
        }

        $at ??= CarbonImmutable::now();
        $signals = IntegrationHealthSignal::query()->where('site_id', $siteId)->where('occurred_at', '<=', $at);
        $lastCheck = (clone $signals)->where('kind', 'health_check')->orderByDesc('occurred_at')->first();
        $lastTestEvent = (clone $signals)->where('kind', 'test_event')->orderByDesc('occurred_at')->first();
        $lastSelfTest = (clone $signals)->where(function ($query): void {
            $query->where(fn ($q) => $q->where('kind', 'health_check')->where('status', 'passed'))
                ->orWhere('kind', 'test_event');
        })->orderByDesc('occurred_at')->first();
        $genuine = (clone $signals)->where('kind', 'request')->where('status', 'success')->orderByDesc('occurred_at')->first();
        $lastActivity = (clone $signals)->orderByDesc('occurred_at')->first();
        $recentFailures = (clone $signals)->where('kind', 'request')->where('status', 'failed')->where('occurred_at', '>=', $at->subDay())->count();
        $hours = max(1, (int) config('affiliate-network.health.inactivity_hours', 168));
        $inactive = $genuine === null || $genuine->occurred_at->lt($at->subHours($hours));
        $lastSuccess = $genuine ?? $lastSelfTest;

        return [
            'site_id' => $siteId,
            'last_check_at' => $lastCheck?->occurred_at->toIso8601String(),
            'last_check_status' => $lastCheck?->status,
            'last_success_at' => $lastSuccess?->occurred_at->toIso8601String(),
            'last_self_test_at' => $lastSelfTest?->occurred_at->toIso8601String(),
            'last_test_event_at' => $lastTestEvent?->occurred_at->toIso8601String(),
            'last_genuine_activity_at' => $genuine?->occurred_at->toIso8601String(),
            'last_activity_at' => $lastActivity?->occurred_at->toIso8601String(),
            'recent_failure_count' => $recentFailures,
            'inactive' => $inactive,
            'inactive_reason' => $inactive ? 'no_recent_genuine_merchant_activity' : null,
        ];
    }
}
