<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Postbacks\EntryPoints\Jobs;

use AIArmada\AffiliateNetwork\Exceptions\PostbackDeliveryInProgress;
use AIArmada\AffiliateNetwork\Features\Postbacks\Actions\DeliverCreatorPostback;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\SerializesModels;

final class DeliverCreatorPostbackJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries;

    public function __construct(
        public readonly string $deliveryId,
    ) {
        $this->tries = max(1, (int) config('affiliate-network.creator_postbacks.max_attempts', 3));
    }

    public function handle(DeliverCreatorPostback $deliver): void
    {
        try {
            $deliver->execute($this->deliveryId);
        } catch (PostbackDeliveryInProgress $exception) {
            if ($this->job === null || $this->job instanceof SyncJob) {
                return;
            }

            $queue = $this->queue;
            $configuredQueue = config('affiliate-network.creator_postbacks.queue');

            if (! is_string($queue) || $queue === '') {
                $queue = is_string($configuredQueue) && $configuredQueue !== '' ? $configuredQueue : null;
            }

            $replacement = self::dispatch($this->deliveryId)->delay($exception->retryAfterSeconds);

            if ($queue !== null) {
                $replacement->onQueue($queue);
            }

            if ($this->connection !== null) {
                $replacement->onConnection($this->connection);
            }

            $this->delete();
        }
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        $backoff = config('affiliate-network.creator_postbacks.backoff_seconds', [10, 60, 300]);

        if (! is_array($backoff)) {
            return [10, 60, 300];
        }

        return array_values(array_map(static fn (mixed $seconds): int => (int) $seconds, $backoff));
    }
}
