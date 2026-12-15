<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers\Affiliates;

use AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Listeners\FinalizeNetworkAttribution;
use AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Listeners\RecordProvisionalNetworkConversion;
use AIArmada\Affiliates\Features\Conversions\Api\OrderCommissionPipeline;
use AIArmada\Orders\Events\CommissionAttributionRequired;

final readonly class NetworkOrderCommissionPipeline implements OrderCommissionPipeline
{
    public function __construct(private OrderCommissionPipeline $pipeline) {}

    public function handle(CommissionAttributionRequired $event): void
    {
        if (! config('affiliate-network.checkout.enabled', false)
            || ! config('affiliate-network.checkout.listen_for_orders', true)
            || data_get($event->order->metadata, 'payment_data.affiliate_commission.strategy') === 'registration_lines') {
            $this->pipeline->handle($event);

            return;
        }

        app(RecordProvisionalNetworkConversion::class)->handle($event);
        $this->pipeline->handle($event);
        app(FinalizeNetworkAttribution::class)->handle($event);
    }
}
