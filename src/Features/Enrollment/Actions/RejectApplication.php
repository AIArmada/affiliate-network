<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Enrollment\Actions;

use AIArmada\AffiliateNetwork\Data\ApplicationStatus;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferApplication;
use Carbon\CarbonImmutable;
use RuntimeException;

final class RejectApplication
{
    public function execute(AffiliateOfferApplication $application, string $reason, ?string $reviewedBy = null): AffiliateOfferApplication
    {
        $connection = $application->getConnection();

        return $connection->transaction(function () use ($application, $reason, $reviewedBy): AffiliateOfferApplication {
            $application = $application->newQuery()
                ->whereKey($application->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($application->status === ApplicationStatus::Rejected) {
                return $application;
            }

            if (! $application->isPending()) {
                throw new RuntimeException('Only pending applications can be rejected.');
            }

            if (! $application->update([
                'status' => ApplicationStatus::Rejected,
                'rejection_reason' => $reason,
                'reviewed_by' => $reviewedBy,
                'reviewed_at' => CarbonImmutable::now(),
                'rejected_at' => CarbonImmutable::now(),
            ])) {
                throw new RuntimeException('Application rejection was cancelled.');
            }

            return $application->refresh();
        });
    }
}
