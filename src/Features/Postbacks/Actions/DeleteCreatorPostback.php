<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Postbacks\Actions;

use AIArmada\AffiliateNetwork\Contracts\AffiliateIdentityResolver;
use AIArmada\AffiliateNetwork\Features\Postbacks\Models\CreatorPostbackDelivery;
use AIArmada\AffiliateNetwork\Features\Postbacks\Models\CreatorPostbackEndpoint;
use Illuminate\Auth\Access\AuthorizationException;

final readonly class DeleteCreatorPostback
{
    public function __construct(private AffiliateIdentityResolver $identities) {}

    public function execute(string $endpointId): void
    {
        (new CreatorPostbackEndpoint)->getConnection()->transaction(function () use ($endpointId): void {
            $endpoint = CreatorPostbackEndpoint::query()->whereKey($endpointId)->lockForUpdate()->first();

            if ($endpoint === null) {
                return;
            }

            if ($this->identities->findAccessible($endpoint->affiliate_id) === null) {
                throw new AuthorizationException;
            }

            CreatorPostbackDelivery::query()
                ->where('endpoint_id', $endpointId)
                ->delete();

            $endpoint->delete();
        });
    }
}
