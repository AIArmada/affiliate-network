<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Attribution\EntryPoints\Listeners;

use AIArmada\AffiliateNetwork\Features\Attribution\Actions\SynchronizeLinkClicks;
use AIArmada\Links\Events\LinkClicked;

final readonly class SynchronizeNetworkLinkClicks
{
    public function __construct(private SynchronizeLinkClicks $counts) {}

    public function handle(LinkClicked $event): void
    {
        if (! $event->click->exists || $event->click->is_bot
            || $event->link->subject_type === null || $event->link->subject_id === null
            || $event->click->link_id !== (string) $event->link->getKey()) {
            return;
        }

        $this->counts->execute(
            (string) $event->link->getKey(),
            $event->link->subject_type,
            $event->link->subject_id,
            (string) $event->click->getKey(),
        );
    }
}
