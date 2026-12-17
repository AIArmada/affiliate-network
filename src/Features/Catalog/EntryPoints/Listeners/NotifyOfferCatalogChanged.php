<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Catalog\EntryPoints\Listeners;

use AIArmada\AffiliateNetwork\Contracts\NotificationDispatcher;
use AIArmada\AffiliateNetwork\Data\NotificationPayload;
use AIArmada\AffiliateNetwork\Events\OfferCatalogChanged;

final readonly class NotifyOfferCatalogChanged
{
    public function __construct(
        private NotificationDispatcher $dispatcher,
    ) {}

    public function handle(OfferCatalogChanged $event): void
    {
        $this->dispatcher->dispatchToOwner(
            ownerType: $event->ownerType,
            ownerId: $event->ownerId,
            purpose: 'catalog_changed',
            subjectType: 'affiliate_offer',
            subjectId: $event->offerId,
            idempotencyKey: 'catalog-change:' . $event->offerId . ':' . $event->occurrenceId,
            payload: new NotificationPayload(
                title: 'Catalog offer changed',
                body: sprintf('%s changed (%s).', $event->name, implode(', ', $event->changes)),
                context: [
                    'offer_id' => $event->offerId,
                    'site_id' => $event->siteId,
                    'status' => $event->status,
                    'changes' => $event->changes,
                    'occurred_at' => $event->occurredAt,
                ],
            ),
        );
    }
}
