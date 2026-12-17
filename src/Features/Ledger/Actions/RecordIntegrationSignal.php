<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Features\Ledger\Models\IntegrationHealthSignal;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class RecordIntegrationSignal
{
    public function __construct(private SitesApi $sites) {}

    /** @param array<string, mixed>|null $details */
    public function execute(string $siteId, string $kind, string $status, string $reference, ?string $summary = null, ?array $details = null, ?string $idempotencyKey = null): IntegrationHealthSignal
    {
        $site = $this->sites->findByIdUnscoped($siteId);

        if ($site === null) {
            throw new InvalidArgumentException('Integration health signal requires an existing site.');
        }

        $owner = OwnerContext::fromTypeAndIdOrFail($site->ownerType, $site->ownerId);

        return OwnerContext::withOwner($owner, function () use ($siteId, $kind, $status, $reference, $summary, $details, $idempotencyKey): IntegrationHealthSignal {
            $attributes = [
                'kind' => $kind,
                'status' => $status,
                'reference' => $reference,
                'summary' => $summary,
                'details' => $details,
                'occurred_at' => CarbonImmutable::now(),
            ];

            if ($idempotencyKey === null) {
                return IntegrationHealthSignal::query()->create(['site_id' => $siteId] + $attributes);
            }

            return IntegrationHealthSignal::query()->createOrFirst([
                'site_id' => $siteId,
                'idempotency_key' => $idempotencyKey,
            ], $attributes);
        });
    }
}
