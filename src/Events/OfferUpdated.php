<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

final readonly class OfferUpdated
{
    use Dispatchable;
    use SerializesModels;

    public string $occurrenceId;

    public function __construct(
        public string $offerId,
        public string $siteId,
        public string $name,
        public string $slug,
        public string $status,
        public string $occurredAt,
        public ?string $ownerType = null,
        public string | int | null $ownerId = null,
    ) {
        $this->occurrenceId = (string) Str::uuid7();
    }
}
