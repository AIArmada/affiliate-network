<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Features\Ledger\Models\IntegrationHealthSignal;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use InvalidArgumentException;

final readonly class HandleMerchantTestEvent
{
    public function __construct(
        private SitesApi $sites,
        private RecordIntegrationSignal $signals,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function execute(string $siteId, array $payload): array
    {
        $site = $this->sites->findByIdUnscoped($siteId);

        if ($site === null || ! $site->isVerified()) {
            throw new InvalidArgumentException('Merchant test events require a verified site.');
        }

        $kind = is_string($payload['kind'] ?? null) ? mb_strtolower(mb_trim($payload['kind'])) : 'conversion';

        if (! in_array($kind, ['conversion', 'refund', 'reversal', 'dedup'], true)) {
            throw new InvalidArgumentException('Test event kind must be conversion, refund, reversal or dedup.');
        }

        if (in_array($kind, ['refund', 'reversal'], true)) {
            $kind = 'refund';
        }

        $reference = is_string($payload['external_reference'] ?? null) ? mb_trim($payload['external_reference']) : '';

        if ($reference === '' || mb_strlen($reference) > 120) {
            throw new InvalidArgumentException('Test event requires an external_reference up to 120 characters.');
        }

        $currency = is_string($payload['currency'] ?? null) ? mb_strtoupper(mb_trim($payload['currency'])) : '';

        if (mb_strlen($currency) !== 3) {
            throw new InvalidArgumentException('Test event requires an ISO currency code.');
        }

        $revenue = filter_var($payload['revenue_minor'] ?? 0, FILTER_VALIDATE_INT);
        $revenueMinor = $revenue === false ? -1 : (int) $revenue;

        if ($revenueMinor < 0) {
            throw new InvalidArgumentException('Test event revenue_minor must be a non-negative integer.');
        }

        $commissionInput = $payload['commission_minor'] ?? null;
        $commissionMinor = null;

        if ($commissionInput !== null) {
            $validated = filter_var($commissionInput, FILTER_VALIDATE_INT);
            $commissionMinor = $validated === false ? -1 : (int) $validated;

            if ($commissionMinor < 0) {
                throw new InvalidArgumentException('Test event commission_minor must be a non-negative integer.');
            }
        }

        $requestHash = hash('sha256', json_encode(['kind' => $kind, 'external_reference' => $reference, 'revenue_minor' => $revenueMinor, 'currency' => $currency, 'commission_minor' => $commissionMinor, 'reverses_reference' => is_string($payload['reverses_reference'] ?? null) ? mb_trim($payload['reverses_reference']) : null], JSON_THROW_ON_ERROR));
        $conversionKey = 'test-event:' . $siteId . ':conversion:' . $reference;
        $currentKey = 'test-event:' . $siteId . ':' . $kind . ':' . $reference;

        if ($kind === 'dedup') {
            $existing = IntegrationHealthSignal::query()->withoutOwnerScope()->where('idempotency_key', $conversionKey)->first();

            if ($existing === null) {
                throw new InvalidArgumentException('Dedup test requires a previously recorded test conversion reference.');
            }

            return $this->response($existing, true);
        }

        $existing = IntegrationHealthSignal::query()->withoutOwnerScope()->where('idempotency_key', $currentKey)->first();

        if ($existing !== null) {
            if (($existing->details['request_hash'] ?? null) !== $requestHash) {
                throw new InvalidArgumentException('Test event reference conflicts with different simulated terms.');
            }

            return $this->response($existing, true);
        }

        if ($kind === 'refund') {
            $baseReference = is_string($payload['reverses_reference'] ?? null) ? mb_trim($payload['reverses_reference']) : $reference;
            $base = IntegrationHealthSignal::query()->withoutOwnerScope()->where('idempotency_key', 'test-event:' . $siteId . ':conversion:' . $baseReference)->first();

            if ($base === null) {
                throw new InvalidArgumentException('Refund preview requires an existing simulated conversion reference.');
            }

            $preview = -max(0, (int) ($base->details['commission_preview_minor'] ?? 0));
            $baseCurrency = (string) ($base->details['currency'] ?? $currency);

            if ($baseCurrency !== $currency) {
                throw new InvalidArgumentException('Refund preview currency must match the simulated conversion currency.');
            }
        } else {
            $baseReference = null;
            $preview = $commissionMinor ?? intdiv($revenueMinor * 1000, 10000);
        }

        $signal = $this->signals->execute(
            siteId: $siteId,
            kind: 'test_event',
            status: $kind === 'conversion' ? 'simulated_conversion' : 'simulated_reversal',
            reference: $reference,
            summary: 'Isolated merchant test event; no financial obligation created',
            details: [
                'mode' => 'merchant_test_event',
                'genuine_evidence' => false,
                'financial_effects' => false,
                'external_payout_calls' => false,
                'kind' => $kind,
                'external_reference' => $reference,
                'revenue_minor' => $revenueMinor,
                'currency' => $currency,
                'commission_preview_minor' => $preview,
                'base_reference' => $baseReference,
                'request_hash' => $requestHash,
            ],
            idempotencyKey: $currentKey,
        );

        if ($signal->site_id !== $siteId || ($signal->details['request_hash'] ?? null) !== $requestHash) {
            throw new InvalidArgumentException('Test event reference conflicts with different simulated terms.');
        }

        return $this->response($signal, ! $signal->wasRecentlyCreated);
    }

    /** @return array<string, mixed> */
    private function response(IntegrationHealthSignal $signal, bool $duplicate): array
    {
        $details = $signal->details ?? [];
        $details['duplicate'] = $duplicate;
        $details['signal_id'] = (string) $signal->getKey();

        return $details;
    }
}
