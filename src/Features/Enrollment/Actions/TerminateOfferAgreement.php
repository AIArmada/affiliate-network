<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Enrollment\Actions;

use AIArmada\AffiliateNetwork\Contracts\CommercialAgreementAuthorizer;
use AIArmada\AffiliateNetwork\Data\AgreementStatus;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferAgreement;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

final class TerminateOfferAgreement
{
    public function __construct(private readonly ?CommercialAgreementAuthorizer $authorizer = null) {}

    public function execute(string $agreementId, ?string $reason = null, ?string $actorReference = null): AffiliateOfferAgreement
    {
        $actorReference = $actorReference === null ? null : mb_trim($actorReference);

        if ($actorReference === null || $actorReference === '' || $this->authorizer === null) {
            throw new AuthorizationException('Commercial agreement termination authority is not configured for an actor.');
        }

        if (mb_strlen($actorReference) > 255) {
            throw ValidationException::withMessages(['actor_reference' => 'The terminating actor reference must not exceed 255 characters.']);
        }

        $this->authorizer->assertCanManage($agreementId, $actorReference);

        $preview = AffiliateOfferAgreement::query()->whereKey($agreementId)->firstOrFail();

        return (new AffiliateOfferAgreement)->getConnection()->transaction(function () use ($agreementId, $reason, $actorReference, $preview): AffiliateOfferAgreement {
            AffiliateOffer::query()->whereKey($preview->offer_id)->lockForUpdate()->firstOrFail();
            $agreement = AffiliateOfferAgreement::query()->whereKey($agreementId)->lockForUpdate()->firstOrFail();

            $this->authorizer->assertCanManage($agreementId, $actorReference);

            if ($agreement->status !== AgreementStatus::Accepted) {
                throw new InvalidArgumentException('Only accepted commercial agreements can be terminated.');
            }

            $now = CarbonImmutable::now();
            $successors = AffiliateOfferAgreement::query()
                ->where('offer_id', $agreement->offer_id)
                ->where('affiliate_id', $agreement->affiliate_id)
                ->where('version', '>', $agreement->version)
                ->whereNotNull('accepted_at')
                ->get();

            foreach ($successors as $successor) {
                $start = $successor->effectiveStart();

                if ($start !== null && $start->lte($now) && ! $successor->wasCancelledBeforeStart()) {
                    throw new InvalidArgumentException('Superseded commercial agreements cannot be terminated.');
                }
            }

            if (! $agreement->forceFill([
                'status' => AgreementStatus::Terminated,
                'terminated_at' => $now,
                'termination_reason' => $reason === null ? null : mb_trim($reason),
                'terminated_by' => $actorReference,
            ])->save()) {
                throw new RuntimeException('Commercial agreement termination was cancelled.');
            }

            return $agreement->refresh();
        });
    }
}
