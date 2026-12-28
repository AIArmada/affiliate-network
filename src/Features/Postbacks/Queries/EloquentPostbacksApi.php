<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Postbacks\Queries;

use AIArmada\AffiliateNetwork\Contracts\AffiliateIdentityResolver;
use AIArmada\AffiliateNetwork\Data\NetworkLegSnapshot;
use AIArmada\AffiliateNetwork\Data\PostbackDeliveryStatus;
use AIArmada\AffiliateNetwork\Data\PostbackEventType;
use AIArmada\AffiliateNetwork\Exceptions\PostbackDeliveryInProgress;
use AIArmada\AffiliateNetwork\Features\Postbacks\Actions\ConfigureCreatorPostback;
use AIArmada\AffiliateNetwork\Features\Postbacks\Actions\DeleteCreatorPostback;
use AIArmada\AffiliateNetwork\Features\Postbacks\Actions\DeliverCreatorPostback;
use AIArmada\AffiliateNetwork\Features\Postbacks\Actions\EnqueueCreatorPostbacks;
use AIArmada\AffiliateNetwork\Features\Postbacks\Api\CreatorPostbackRecord;
use AIArmada\AffiliateNetwork\Features\Postbacks\Api\PostbacksApi;
use AIArmada\AffiliateNetwork\Features\Postbacks\EntryPoints\Jobs\DeliverCreatorPostbackJob;
use AIArmada\AffiliateNetwork\Features\Postbacks\Models\CreatorPostbackDelivery;
use AIArmada\AffiliateNetwork\Features\Postbacks\Models\CreatorPostbackEndpoint;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;

final class EloquentPostbacksApi implements PostbacksApi
{
    public function __construct(private readonly AffiliateIdentityResolver $identities) {}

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
        $connection = (new CreatorPostbackDelivery)->getConnection();
        $maxAttempts = max(1, (int) config('affiliate-network.creator_postbacks.max_attempts', 3));

        $connection->transaction(function () use ($deliveryId, $maxAttempts): void {
            $delivery = CreatorPostbackDelivery::query()->lockForUpdate()->whereKey($deliveryId)->first();

            if (! $delivery instanceof CreatorPostbackDelivery || ! $this->canAccessDelivery($delivery)) {
                throw new AuthorizationException;
            }

            if ($delivery->status !== PostbackDeliveryStatus::Delivered
                && ! $delivery->lease_expires_at?->isFuture()
                && (int) $delivery->attempts >= $maxAttempts) {
                $delivery->forceFill([
                    'status' => PostbackDeliveryStatus::Pending,
                    'attempts' => 0,
                    'attempt_token' => null,
                    'lease_expires_at' => null,
                    'last_error' => null,
                ])->save();
            }
        }, attempts: 3);

        try {
            return app(DeliverCreatorPostback::class)->execute($deliveryId)->status;
        } catch (PostbackDeliveryInProgress) {
            $delivery = CreatorPostbackDelivery::query()->whereKey($deliveryId)->first();

            return $delivery === null ? PostbackDeliveryStatus::Pending : $delivery->status;
        }
    }

    public function enqueueForLeg(NetworkLegSnapshot $leg, PostbackEventType $eventType): int
    {
        return app(EnqueueCreatorPostbacks::class)->execute($leg, $eventType);
    }

    public function redriveStuckDeliveries(): int
    {
        if (! config('affiliate-network.creator_postbacks.enabled', true)) {
            return 0;
        }

        if (OwnerScopeConfigFactory::fromConfig('affiliate-network.owner')->enabled && ! OwnerContext::isExplicitGlobal()) {
            throw new AuthorizationException;
        }

        $queue = config('affiliate-network.creator_postbacks.queue');
        $queue = is_string($queue) && $queue !== '' ? $queue : null;
        $redriven = 0;
        $now = CarbonImmutable::now();
        $staleBefore = $now->subMinutes(15);
        $terminalErrors = ['endpoint_missing', 'endpoint_disabled', 'signing_secret_invalid', 'max_attempts_exhausted'];
        $maxAttempts = max(1, (int) config('affiliate-network.creator_postbacks.max_attempts', 3));

        CreatorPostbackDelivery::query()
            ->whereIn('status', [PostbackDeliveryStatus::Pending, PostbackDeliveryStatus::Failed])
            ->where('updated_at', '<=', $staleBefore)
            ->where(static function ($query) use ($now, $staleBefore, $terminalErrors, $maxAttempts): void {
                $query->where(static fn ($query) => $query
                    ->where('status', PostbackDeliveryStatus::Pending)
                    ->where('attempts', 0)
                    ->whereNull('lease_expires_at')
                    ->where('created_at', '<=', $staleBefore))
                    ->orWhere(static fn ($query) => $query
                        ->where('attempts', '>=', 1)
                        ->where('attempts', '<', $maxAttempts)
                        ->whereNotNull('lease_expires_at')
                        ->where('lease_expires_at', '<=', $now)
                        ->where(static fn ($query) => $query->whereNull('last_error')->orWhereNotIn('last_error', $terminalErrors)))
                    ->orWhere(static fn ($query) => $query
                        ->where('status', PostbackDeliveryStatus::Failed)
                        ->where('attempts', '>=', 1)
                        ->where('attempts', '<', $maxAttempts)
                        ->whereNull('lease_expires_at')
                        ->where(static fn ($query) => $query->whereNull('last_error')->orWhereNotIn('last_error', $terminalErrors)))
                    ->orWhere(static fn ($query) => $query
                        ->where('attempts', '>=', $maxAttempts)
                        ->whereNotNull('lease_expires_at')
                        ->where('lease_expires_at', '<=', $now)
                        ->whereNull('last_error'));
            })
            ->chunkById(500, function (Collection $deliveries) use ($queue, &$redriven): void {
                foreach ($deliveries as $delivery) {
                    $job = DeliverCreatorPostbackJob::dispatch((string) $delivery->getKey());

                    if ($queue !== null) {
                        $job->onQueue($queue);
                    }

                    $delivery->touch();
                    $redriven++;
                }
            });

        return $redriven;
    }

    public function endpointsFor(string $affiliateId, ?string $offerId, PostbackEventType $eventType): array
    {
        if ($this->identities->findAccessible($affiliateId) === null) {
            return [];
        }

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

        if (! $delivery instanceof CreatorPostbackDelivery || ! $this->canAccessDelivery($delivery)) {
            return null;
        }

        return [
            'id' => (string) $delivery->getKey(),
            'status' => $delivery->status,
            'http_status' => $delivery->http_status,
            'attempts' => (int) $delivery->attempts,
        ];
    }

    private function canAccessDelivery(CreatorPostbackDelivery $delivery): bool
    {
        $endpoint = $delivery->endpoint()->first();

        return $endpoint !== null && $this->identities->findAccessible($endpoint->affiliate_id) !== null;
    }
}
