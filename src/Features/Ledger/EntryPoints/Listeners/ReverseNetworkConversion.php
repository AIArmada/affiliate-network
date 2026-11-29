<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Listeners;

use AIArmada\AffiliateNetwork\Features\Ledger\Actions\ReverseConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Api\LedgerApi;
use AIArmada\AffiliateNetwork\Platform\LedgerSourceRef;

final class ReverseNetworkConversion
{
    public function __construct(
        private readonly LedgerApi $ledger,
        private readonly ReverseConversionLeg $reverseConversionLeg,
    ) {}

    public function handle(mixed $event): void
    {
        if (! is_object($event) || ! property_exists($event, 'eventType') || ! is_string($event->eventType)) {
            return;
        }

        $origin = property_exists($event, 'origin') ? $event->origin : null;
        $sourceRef = property_exists($event, 'sourceRef') ? $event->sourceRef : null;
        $externalReference = property_exists($event, 'externalReference') ? $event->externalReference : null;
        $reason = property_exists($event, 'reason') && is_string($event->reason) ? $event->reason : 'refund';

        if ($origin !== 'marketplace'
            || ! is_string($sourceRef) || $sourceRef === ''
            || ! is_string($externalReference) || $externalReference === '') {
            return;
        }

        $eventType = $event->eventType;
        $parsed = LedgerSourceRef::parse($sourceRef);
        $leg = $this->ledger->findLegByLinkOrCouponUnscoped(
            $parsed['link_id'],
            $parsed['coupon_code'],
            $externalReference,
            $eventType,
            $parsed['site_id'],
            $parsed['offer_id'],
        );

        if ($leg === null) {
            return;
        }

        $this->reverseConversionLeg->execute($leg->id, $reason);
    }
}
