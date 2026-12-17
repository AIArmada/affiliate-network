<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Enrollment;

use AIArmada\AffiliateNetwork\Contracts\AffiliateReferenceReader;
use AIArmada\AffiliateNetwork\Events\ApplicationApproved;
use AIArmada\AffiliateNetwork\Events\ApplicationSubmitted;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\ApplicationSignalReader;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\EnrollmentApi;
use AIArmada\AffiliateNetwork\Features\Enrollment\EntryPoints\Listeners\NotifyApplicationApproved;
use AIArmada\AffiliateNetwork\Features\Enrollment\EntryPoints\Listeners\NotifyApplicationSubmitted;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferAgreement;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferApplication;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferInvitation;
use AIArmada\AffiliateNetwork\Features\Enrollment\Queries\EloquentEnrollmentApi;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->tag([Queries\EnrollmentAffiliateReferences::class], AffiliateReferenceReader::class);
        $app->bind(EnrollmentApi::class, EloquentEnrollmentApi::class);
        $app->bind(ApplicationSignalReader::class, EloquentEnrollmentApi::class);

        config([
            'affiliate-network.models.offer_application' => AffiliateOfferApplication::class,
            'affiliate-network.models.offer_invitation' => AffiliateOfferInvitation::class,
            'affiliate-network.models.offer_agreement' => AffiliateOfferAgreement::class,
        ]);
    }

    public function boot(): void
    {
        $app = $this->app;

        Event::listen(ApplicationSubmitted::class, NotifyApplicationSubmitted::class);
        Event::listen(ApplicationApproved::class, NotifyApplicationApproved::class);
    }
}
