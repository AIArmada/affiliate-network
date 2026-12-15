<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Enrollment\Actions;

use AIArmada\AffiliateNetwork\Data\ApplicationStatus;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferApplication;
use Carbon\CarbonImmutable;
use RuntimeException;

final class RevokeApplication
{
    public function execute(AffiliateOfferApplication $application, string $reason, ?string $reviewedBy = null): AffiliateOfferApplication
    {
        $connection = $application->getConnection();

        return $connection->transaction(function () use ($application, $reason, $reviewedBy): AffiliateOfferApplication {
            $application = $application->newQuery()
                ->whereKey($application->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($application->status === ApplicationStatus::Revoked) {
                return $application;
            }

            if (! $application->isApproved()) {
                throw new RuntimeException('Only approved applications can be revoked.');
            }

            if (! $application->update([
                'status' => ApplicationStatus::Revoked,
                'rejection_reason' => $reason,
                'reviewed_by' => $reviewedBy,
                'reviewed_at' => CarbonImmutable::now(),
                'revoked_at' => CarbonImmutable::now(),
            ])) {
                throw new RuntimeException('Application revocation was cancelled.');
            }

            return $application->refresh();
        });
    }
}
