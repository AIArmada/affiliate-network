<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Contracts\Fulfillment;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\NetworkLegSnapshot;
use AIArmada\AffiliateNetwork\Events\ConversionLocked;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\ResolveLegOwnerQuery;
use AIArmada\AffiliateNetwork\Features\Postbacks\Api\PostbacksApi;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

final class LockMaturedLegs
{
    public function __construct(
        private readonly SitesApi $sites,
        private readonly Fulfillment $fulfillment,
        private readonly FulfillConversionLeg $fulfillConversionLeg,
        private readonly ResolveLegOwnerQuery $owners,
        private readonly ?PostbacksApi $postbacks = null,
    ) {}

    /**
     * @return list<string>
     */
    public function execute(?CarbonImmutable $asOf = null): array
    {
        return $this->lockMatured($asOf, null, null);
    }

    /** @return list<string> */
    public function forMerchantOffer(string $offerId, ?CarbonImmutable $asOf = null): array
    {
        $siteId = app(AuthorizeMerchantLedgerAccess::class)->offer($offerId);

        return $this->lockMatured($asOf, $offerId, $siteId);
    }

    /** @return list<string> */
    private function lockMatured(?CarbonImmutable $asOf, ?string $offerId, ?string $siteId): array
    {
        $asOf ??= CarbonImmutable::now();

        if ($asOf->isFuture()) {
            throw new InvalidArgumentException('Maturity cutoff cannot be in the future.');
        }

        $locked = [];
        $failures = [];

        NetworkConversionLeg::query()
            ->withoutGlobalScopes()
            ->when($offerId !== null, fn ($query) => $query->where('offer_id', $offerId)->where('site_id', $siteId))
            ->where('status', LegStatus::Pending)
            ->whereNull('parent_leg_id')
            ->whereNotNull('locks_at')
            ->where('locks_at', '<=', $asOf)
            ->chunkById(500, function (Collection $legs) use (&$locked, &$failures, $asOf, $offerId, $siteId): void {
                foreach ($legs as $leg) {
                    try {
                        $result = $this->lockOne((string) $leg->getKey(), $asOf, $offerId, $siteId);

                        if ($result !== null) {
                            $locked[] = $result;
                        }
                    } catch (AuthorizationException $exception) {
                        throw $exception;
                    } catch (Throwable $exception) {
                        $failures[] = $exception;
                    }
                }
            });

        if ($offerId === null) {
            $postbacks = $this->postbacks ?? (app()->bound(PostbacksApi::class) ? app(PostbacksApi::class) : null);

            if ($postbacks !== null) {
                try {
                    OwnerContext::withOwner(null, fn () => $postbacks->redriveStuckDeliveries());
                } catch (Throwable $exception) {
                    $failures[] = $exception;
                }
            }
        }

        if ($failures !== []) {
            throw new RuntimeException(sprintf('Maturity locking failed for %d leg(s); locked legs were committed and failed legs remain pending for retry.', count($failures)), previous: $failures[0]);
        }

        return $locked;
    }

    private function lockOne(string $legId, CarbonImmutable $asOf, ?string $offerId, ?string $siteId): ?string
    {
        $preview = NetworkConversionLeg::query()
            ->withoutGlobalScopes()
            ->whereKey($legId)
            ->first();

        if (! $preview instanceof NetworkConversionLeg) {
            return null;
        }

        if ($offerId !== null && ($preview->offer_id !== $offerId || $preview->site_id !== $siteId || app(AuthorizeMerchantLedgerAccess::class)->leg($preview) !== $siteId)) {
            throw new InvalidArgumentException('Maturity operation is outside the authorized merchant offer.');
        }

        $owner = $this->owners->forLeg($preview);

        return OwnerContext::withOwner($owner, fn (): ?string => $this->lockInOwnerContext($legId, $asOf, $offerId, $siteId));
    }

    private function lockInOwnerContext(string $legId, CarbonImmutable $asOf, ?string $offerId, ?string $siteId): ?string
    {
        $snapshot = (new NetworkConversionLeg)->getConnection()->transaction(function () use ($legId, $asOf, $offerId, $siteId): ?NetworkLegSnapshot {
            $leg = NetworkConversionLeg::query()
                ->withoutGlobalScopes()
                ->whereKey($legId)
                ->when($offerId !== null, fn ($query) => $query->where('offer_id', $offerId)->where('site_id', $siteId))
                ->where('status', LegStatus::Pending)
                ->whereNull('parent_leg_id')
                ->whereNotNull('locks_at')
                ->where('locks_at', '<=', $asOf)
                ->lockForUpdate()
                ->first();

            if (! $leg instanceof NetworkConversionLeg) {
                return null;
            }

            if (! $leg->forceFill([
                'status' => LegStatus::Posted,
                'locked_at' => CarbonImmutable::now(),
            ])->save()) {
                throw new LogicException('Conversion maturity write was cancelled.');
            }

            NetworkConversionLeg::query()->withoutGlobalScopes()
                ->where('parent_leg_id', $leg->getKey())
                ->where('status', LegStatus::Pending)
                ->update(['status' => LegStatus::Posted->value, 'locked_at' => $leg->locked_at]);

            $this->fulfillIfEligible((string) $leg->getKey());
            $leg->refresh();

            $finalSnapshot = $leg->toSnapshot();

            event(new ConversionLocked($finalSnapshot));

            return $finalSnapshot;
        });

        return $snapshot?->id;
    }

    private function fulfillIfEligible(string $legId): void
    {
        $leg = NetworkConversionLeg::query()->withoutGlobalScopes()->whereKey($legId)->first();

        if (! $leg instanceof NetworkConversionLeg || ! $this->fulfillment->fulfillsAutomatically($leg->payout_operator)) {
            return;
        }

        $site = $leg->site_id === null ? null : $this->sites->findByIdUnscoped((string) $leg->site_id);

        if ($site === null || ! $site->isVerified() || $site->requireSettledForPayout) {
            return;
        }

        $this->fulfillConversionLeg->execute($legId);
    }
}
