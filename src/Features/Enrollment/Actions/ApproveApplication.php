<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Enrollment\Actions;

use AIArmada\AffiliateNetwork\Data\ApplicationStatus;
use AIArmada\AffiliateNetwork\Events\ApplicationApproved;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferRecord;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferApplication;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SiteRecord;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use Carbon\CarbonImmutable;
use RuntimeException;

final class ApproveApplication
{
    public function __construct(
        private readonly CatalogApi $catalog,
        private readonly SitesApi $sites,
    ) {}

    public function execute(AffiliateOfferApplication $application, ?string $reviewedBy = null): AffiliateOfferApplication
    {
        $connection = $application->getConnection();

        return $connection->transaction(function () use ($application, $reviewedBy, $connection): AffiliateOfferApplication {
            $preview = $application->newQuery()->whereKey($application->getKey())->firstOrFail();
            $offer = $this->catalog->lockOfferUnscoped((string) $preview->offer_id, spl_object_id($connection));
            $site = $offer === null ? null : $this->sites->lockSiteUnscoped($offer->siteId, spl_object_id($connection));

            $application = $application->newQuery()
                ->whereKey($application->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($application->isApproved()) {
                return $application;
            }

            if (! $application->isPending()) {
                throw new RuntimeException('Only pending applications can be approved.');
            }

            if (! $offer instanceof OfferRecord || ! $site instanceof SiteRecord || ! $site->isVerified()
                || $offer->id !== (string) $application->offer_id || $site->id !== $offer->siteId) {
                throw new RuntimeException('Applications can only be approved for verified sites.');
            }

            if (! $application->update([
                'status' => ApplicationStatus::Approved,
                'reviewed_by' => $reviewedBy,
                'reviewed_at' => CarbonImmutable::now(),
                'approved_at' => CarbonImmutable::now(),
            ])) {
                throw new RuntimeException('Application approval was cancelled.');
            }

            $fresh = $application->fresh() ?? $application;

            $connection->afterCommit(fn () => event(new ApplicationApproved(
                applicationId: (string) $fresh->getKey(),
                offerId: $offer->id,
                offerName: $offer->name,
                siteId: $offer->siteId,
                affiliateId: (string) $fresh->affiliate_id,
                status: ApplicationStatus::Approved->value,
                occurredAt: ($fresh->approved_at ?? $fresh->updated_at)->toIso8601String(),
                ownerType: $site->ownerType,
                ownerId: $site->ownerId,
            )));

            return $fresh;
        });
    }
}
