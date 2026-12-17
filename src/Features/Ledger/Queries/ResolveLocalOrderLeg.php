<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Queries;

use AIArmada\AffiliateNetwork\Contracts\ProgramAttributionAuthority;
use AIArmada\AffiliateNetwork\Exceptions\CommercialEventConflict;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Platform\AttributionCookie;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\Canceled;
use AIArmada\Orders\States\Fraud;
use AIArmada\Orders\States\Refunded;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Throwable;

final class ResolveLocalOrderLeg
{
    public function lockOrder(string $orderId, int $connectionIdentity): Order
    {
        if (! class_exists(Order::class) || ! Str::isUuid($orderId) || spl_object_id((new Order)->getConnection()) !== $connectionIdentity) {
            throw new CommercialEventConflict('Native conversion requires a persisted order on the shared connection.');
        }

        $order = Order::query()->withoutGlobalScopes()->whereKey($orderId)->lockForUpdate()->first();

        if ($order === null) {
            throw new CommercialEventConflict('Native conversion requires a persisted order on the shared connection.');
        }

        return $order;
    }

    public function assertPosting(Order $order, string $siteId, string $offerId, string $affiliateId, ?string $linkCode, ?string $clickId, ?CarbonImmutable $touch, string $reference, string $eventType, int $revenue, ?string $currency, CarbonImmutable $occurredAt): void
    {
        $this->assertEligible($order);

        $snapshot = $order->metadata['network_attribution'] ?? null;

        if ($order->paid_at === null || ! is_array($snapshot) || ! AttributionCookie::verify($snapshot)
            || $touch === null || $clickId === null || $linkCode === null
            || ($snapshot['site_id'] ?? null) !== $siteId
            || ($snapshot['offer_id'] ?? null) !== $offerId
            || ($snapshot['affiliate_id'] ?? null) !== $affiliateId
            || ($snapshot['link_code'] ?? null) !== $linkCode
            || ($snapshot['click_id'] ?? null) !== $clickId
            || ($snapshot['clicked_at'] ?? null) !== $touch->toIso8601String()
            || ($order->metadata['network_touch_at'] ?? null) !== $touch->toIso8601String()
            || $eventType !== 'purchase'
            || $reference !== (string) ($order->order_number ?? $order->getKey())
            || $revenue !== $order->grand_total
            || $currency === null || mb_strtoupper($currency) !== mb_strtoupper($order->currency)
            || ! $occurredAt->equalTo(CarbonImmutable::instance($order->paid_at)->startOfSecond())) {
            throw new CommercialEventConflict('Native conversion does not match the paid order and signed promotion evidence.');
        }
    }

    /** @return array{attribution_winner: string, attribution_decision_reason: string, local_attribution_evidence: array{engine_touch_at: string|null, network_touch_at: string}} */
    public function assertDecision(Order $order, NetworkConversionLeg $leg, string $winner): array
    {
        $this->assertEligible($order);
        $metadata = $order->metadata ?? [];
        $snapshot = $metadata['network_attribution'] ?? null;
        $touch = $leg->verified_clicked_at;

        if (! is_array($snapshot) || $this->execute($order, $snapshot)?->id !== $leg->id
            || $touch === null || ($metadata['network_touch_at'] ?? null) !== $touch->toIso8601String()
            || ! array_key_exists('engine_touch_at', $metadata)
            || ($metadata['attribution_winner'] ?? null) !== $winner) {
            throw new CommercialEventConflict('Native provisional conversion has no matching authoritative order decision.');
        }

        $engine = $metadata['engine_touch_at'];

        if ($engine !== null && (! is_string($engine) || $engine === '')) {
            throw new CommercialEventConflict('Native order engine touch is invalid.');
        }

        try {
            $engineTouch = $engine === null ? null : CarbonImmutable::parse($engine)->startOfSecond();
        } catch (Throwable $exception) {
            throw new CommercialEventConflict('Native order engine touch is invalid.', previous: $exception);
        }

        $decision = app(ProgramAttributionAuthority::class)->decide($engineTouch, $touch->startOfSecond(), null, null, true);

        if ($decision['attribution_winner'] !== $winner || ($metadata['attribution_decision_reason'] ?? null) !== $decision['attribution_decision_reason']) {
            throw new CommercialEventConflict('Native order decision conflicts with authoritative attribution.');
        }

        return [...$decision, 'local_attribution_evidence' => [
            'engine_touch_at' => $engineTouch?->utc()->toIso8601String(),
            'network_touch_at' => $touch->utc()->startOfSecond()->toIso8601String(),
        ]];
    }

    /**
     * Authoritative pricing facts read from the locked native order. These
     * are internal ledger facts, never client-supplied metadata values.
     *
     * @return array{lines: list<array<string, mixed>>, order_discount_minor: int, order_shipping_minor: int, subtotal_minor: int, customer_type: string|null, customer_id: string|null, order_owner_type: string|null, order_owner_id: string|null, renewal_of: string|null, subscription_reference: string|null, conversion_type: string, source_event_id: string|null, external_reference: string|null}
     */
    public function pricingFacts(Order $order): array
    {
        $metadata = is_array($order->metadata) ? $order->metadata : [];
        $renewalOf = $this->metadataString($metadata, 'renewal_of');
        $subscriptionReference = $this->metadataString($metadata, 'subscription_reference')
            ?? $this->metadataString($metadata, 'subscription_id');
        $explicitConversionType = $this->metadataString($metadata, 'affiliate_conversion_type');

        return [
            'lines' => $this->orderLines($order),
            'order_discount_minor' => (int) $order->discount_total,
            'order_shipping_minor' => (int) $order->shipping_total,
            'subtotal_minor' => (int) $order->subtotal,
            'customer_type' => $this->metadataString(['customer_type' => $order->customer_type], 'customer_type'),
            'customer_id' => $this->metadataString(['customer_id' => $order->customer_id === null ? null : (string) $order->customer_id], 'customer_id'),
            'order_owner_type' => $order->owner_type,
            'order_owner_id' => $order->owner_id === null ? null : (string) $order->owner_id,
            'renewal_of' => $renewalOf,
            'subscription_reference' => $subscriptionReference,
            'conversion_type' => $explicitConversionType ?? ($renewalOf !== null ? 'renewal' : 'purchase'),
            'source_event_id' => (string) $order->getKey(),
            'external_reference' => (string) ($order->order_number ?? $order->getKey()),
        ];
    }

    /** @param array<string, mixed> $facts */
    public function pricingFactsHash(array $facts): string
    {
        return hash('sha256', json_encode(self::canonicalize($facts), JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $metadata */
    private function metadataString(array $metadata, string $key): ?string
    {
        $value = $metadata[$key] ?? null;

        if (! is_string($value)) {
            return null;
        }

        $value = mb_trim($value);

        return $value === '' ? null : $value;
    }

    /** @return list<array<string, mixed>> */
    private function orderLines(Order $order): array
    {
        $items = $order->items->sortBy(fn ($item): string => (string) $item->getKey())->values();

        if ($items->isEmpty()) {
            return [];
        }

        $lines = [];

        foreach ($items as $item) {
            $metadata = is_array($item->metadata) ? $item->metadata : [];
            $options = is_array($item->options) ? $item->options : [];

            $lines[] = [
                'key' => (string) $item->getKey(),
                'sku' => $item->sku,
                'purchasable_type' => $item->purchasable_type,
                'purchasable_id' => $item->purchasable_id !== null ? (string) $item->purchasable_id : null,
                'category' => $metadata['category'] ?? $options['category'] ?? null,
                'quantity' => (int) $item->quantity,
                'unit_price_minor' => (int) $item->unit_price,
                'discount_minor' => (int) $item->discount_amount,
                'tax_minor' => (int) $item->tax_amount,
                'net_revenue_minor' => $metadata['affiliate_net_revenue_minor'] ?? null,
                'margin_minor' => $metadata['affiliate_margin_minor'] ?? null,
            ];
        }

        return $lines;
    }

    private static function canonicalize(mixed $value): mixed
    {
        if (is_array($value)) {
            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map(self::canonicalize(...), $value);
        }

        return $value;
    }

    private function assertEligible(Order $order): void
    {
        if ($order->paid_at === null || $order->commission_attributed_at !== null
            || $order->status instanceof Canceled || $order->status instanceof Fraud || $order->status instanceof Refunded
            || data_get($order->metadata, 'payment_data.affiliate_commission.strategy') === 'registration_lines') {
            throw new CommercialEventConflict('Native conversion requires an eligible paid order with uncompleted whole-order attribution.');
        }
    }

    /** @param array<string, mixed> $attribution */
    public function execute(Order $order, array $attribution): ?NetworkConversionLeg
    {
        $id = $attribution['leg_id'] ?? null;

        if (! is_string($id) || ! Str::isUuid($id) || $order->paid_at === null) {
            return null;
        }

        $leg = NetworkConversionLeg::query()->withoutGlobalScopes()
            ->whereKey($id)
            ->where('local_order_id', (string) $order->getKey())
            ->first();

        if ($leg === null || $leg->verified_click_id === null
            || $leg->verified_clicked_at === null
            || $leg->event_type !== 'purchase'
            || $leg->external_reference !== (string) ($order->order_number ?? $order->getKey())
            || $leg->revenue_minor !== (int) ($order->grand_total ?? 0)
            || $leg->revenue_currency !== mb_strtoupper((string) $order->currency)
            || ! $leg->occurred_at->equalTo(CarbonImmutable::instance($order->paid_at)->startOfSecond())
            || $leg->affiliate_id !== ($attribution['affiliate_id'] ?? null)
            || $leg->offer_id !== ($attribution['offer_id'] ?? null)
            || $leg->site_id !== ($attribution['site_id'] ?? null)
            || $leg->link_id !== ($attribution['link_id'] ?? null)
            || $leg->verified_click_id !== ($attribution['click_id'] ?? null)) {
            return null;
        }

        return $leg;
    }
}
