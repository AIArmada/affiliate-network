<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Postbacks\Queries;

use AIArmada\AffiliateNetwork\Data\NetworkLegSnapshot;
use AIArmada\AffiliateNetwork\Data\PostbackDeliveryStatus;
use AIArmada\AffiliateNetwork\Data\PostbackEventType;
use AIArmada\AffiliateNetwork\Features\Postbacks\Actions\ConfigureCreatorPostback;
use AIArmada\AffiliateNetwork\Features\Postbacks\Actions\DeleteCreatorPostback;
use AIArmada\AffiliateNetwork\Features\Postbacks\Actions\DeliverCreatorPostback;
use AIArmada\AffiliateNetwork\Features\Postbacks\Actions\EnqueueCreatorPostbacks;
use AIArmada\AffiliateNetwork\Features\Postbacks\Api\CreatorPostbackRecord;
use AIArmada\AffiliateNetwork\Features\Postbacks\Api\PostbacksApi;
use AIArmada\AffiliateNetwork\Features\Postbacks\Models\CreatorPostbackDelivery;
use AIArmada\AffiliateNetwork\Features\Postbacks\Models\CreatorPostbackEndpoint;

final class EloquentPostbacksApi implements PostbacksApi
{
    public function configure(string $affiliateId, array $data): CreatorPostbackRecord
    {
        return app(ConfigureCreatorPostback::class)->execute($affiliateId, $data)->toRecord();
    }

    public function update(string $endpointId, string $affiliateId, array $data): CreatorPostbackRecord
    {
        return app(ConfigureCreatorPostback::class)->execute($affiliateId, $data, $endpointId)->toRecord();
    }

    public function delete(string $endpointId): void
    {
        app(DeleteCreatorPostback::class)->execute($endpointId);
    }

    public function retry(string $deliveryId): PostbackDeliveryStatus
    {
        $delivery = CreatorPostbackDelivery::query()->whereKey($deliveryId)->first();

        if ($delivery instanceof CreatorPostbackDelivery
            && $delivery->status !== PostbackDeliveryStatus::Delivered
            && ! $delivery->lease_expires_at?->isFuture()
            && (int) $delivery->attempts >= max(1, (int) config('affiliate-network.creator_postbacks.max_attempts', 3))) {
            $delivery->forceFill([
                'status' => PostbackDeliveryStatus::Pending,
                'attempts' => 0,
                'attempt_token' => null,
                'lease_expires_at' => null,
                'last_error' => null,
            ])->save();
        }

        return app(DeliverCreatorPostback::class)->execute($deliveryId)->status;
    }

    public function enqueueForLeg(NetworkLegSnapshot $leg, PostbackEventType $eventType): int
    {
        return app(EnqueueCreatorPostbacks::class)->execute($leg, $eventType);
    }

    public function endpointsFor(string $affiliateId, ?string $offerId, PostbackEventType $eventType): array
    {
        $records = [];

        $endpoints = CreatorPostbackEndpoint::query()
            ->where('affiliate_id', $affiliateId)
            ->where('is_active', true)
            ->where(function ($query) use ($offerId): void {
                $query->whereNull('offer_id');

                if ($offerId !== null) {
                    $query->orWhere('offer_id', $offerId);
                }
            })
            ->get();

        foreach ($endpoints as $endpoint) {
            if (! $endpoint->subscribesTo($eventType)) {
                continue;
            }

            $records[] = $endpoint->toRecord();
        }

        return $records;
    }

    public function deliveryStatus(string $deliveryId): ?array
    {
        $delivery = CreatorPostbackDelivery::query()->whereKey($deliveryId)->first();

        if (! $delivery instanceof CreatorPostbackDelivery) {
            return null;
        }

        return [
            'id' => (string) $delivery->getKey(),
            'status' => $delivery->status,
            'http_status' => $delivery->http_status,
            'attempts' => (int) $delivery->attempts,
        ];
    }
}
