<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

final readonly class ApplicationSubmitted
{
    use Dispatchable;
    use SerializesModels;

    public string $occurrenceId;

    public function __construct(
        public string $applicationId,
        public string $offerId,
        public string $offerName,
        public string $siteId,
        public string $affiliateId,
        public string $status,
        public string $occurredAt,
        public ?string $ownerType = null,
        public string | int | null $ownerId = null,
    ) {
        $this->occurrenceId = (string) Str::uuid7();
    }
}
