<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

final readonly class OfferCatalogChanged
{
    use Dispatchable;
    use SerializesModels;

    public string $occurrenceId;

    /**
     * @param  list<string>  $changes
     */
    public function __construct(
        public string $offerId,
        public string $siteId,
        public string $name,
        public string $status,
        public array $changes,
        public string $occurredAt,
        public ?string $ownerType = null,
        public string | int | null $ownerId = null,
    ) {
        $this->occurrenceId = (string) Str::uuid7();
    }
}
