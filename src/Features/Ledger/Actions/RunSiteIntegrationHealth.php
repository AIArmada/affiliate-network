<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Features\Ledger\Models\IntegrationHealthSignal;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

final readonly class RunSiteIntegrationHealth
{
    public function __construct(
        private SitesApi $sites,
        private HandleMerchantTestEvent $testEvents,
        private RecordIntegrationSignal $signals,
    ) {}

    public function execute(string $siteId): IntegrationHealthSignal
    {
        $site = $this->sites->findById($siteId);

        if ($site === null || ! $site->isVerified()) {
            throw new InvalidArgumentException('Integration health checks require a verified merchant site.');
        }

        $currency = mb_strtoupper((string) ($site->budgetCurrency ?? config('affiliate-network.currency.default', 'MYR')));
        $reference = 'internal-self-test-' . Str::lower(Str::random(16));
        $checks = ['conversion' => false, 'dedup' => false, 'reversal' => false];
        $error = null;

        try {
            $payload = ['kind' => 'conversion', 'external_reference' => $reference, 'revenue_minor' => 10000, 'commission_minor' => 1000, 'currency' => $currency];
            $conversion = $this->testEvents->execute($siteId, $payload);
            $checks['conversion'] = ($conversion['commission_preview_minor'] ?? null) === 1000 && ($conversion['financial_effects'] ?? true) === false;
            $dedup = $this->testEvents->execute($siteId, $payload);
            $checks['dedup'] = ($dedup['duplicate'] ?? false) === true && ($dedup['signal_id'] ?? null) === ($conversion['signal_id'] ?? false);
            $reversal = $this->testEvents->execute($siteId, ['kind' => 'refund', 'external_reference' => $reference . '-refund', 'reverses_reference' => $reference, 'revenue_minor' => 10000, 'currency' => $currency]);
            $checks['reversal'] = ($reversal['commission_preview_minor'] ?? null) === -1000;
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
        }

        $passed = $error === null && ! in_array(false, $checks, true);

        return $this->signals->execute(
            siteId: $siteId,
            kind: 'health_check',
            status: $passed ? 'passed' : 'failed',
            reference: 'health-check:' . Str::lower(Str::random(16)),
            summary: $passed ? 'isolated test-event conversion, dedup and reversal semantics passed' : 'isolated integration self-test failed',
            details: ['checks' => $checks, 'error' => $error === null ? null : mb_substr($error, 0, 255), 'mode' => 'internal_self_test', 'genuine_evidence' => false, 'financial_effects' => false],
        );
    }
}
