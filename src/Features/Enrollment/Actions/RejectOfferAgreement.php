<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Enrollment\Actions;

use AIArmada\AffiliateNetwork\Contracts\CommercialAgreementAuthorizer;
use AIArmada\AffiliateNetwork\Data\AgreementStatus;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferAgreement;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

final class RejectOfferAgreement
{
    public function __construct(private readonly ?CommercialAgreementAuthorizer $authorizer = null) {}

    public function execute(string $agreementId, ?string $actorReference = null): AffiliateOfferAgreement
    {
        $actorReference = $actorReference === null ? null : mb_trim($actorReference);

        if ($actorReference === null || $actorReference === '' || $this->authorizer === null) {
            throw new AuthorizationException('Commercial agreement rejection authority is not configured for an actor.');
        }

        if (mb_strlen($actorReference) > 255) {
            throw ValidationException::withMessages(['actor_reference' => 'The rejecting actor reference must not exceed 255 characters.']);
        }

        $this->authorizer->assertCanManage($agreementId, $actorReference);

        $preview = AffiliateOfferAgreement::query()->whereKey($agreementId)->firstOrFail();

        return (new AffiliateOfferAgreement)->getConnection()->transaction(function () use ($agreementId, $actorReference, $preview): AffiliateOfferAgreement {
            AffiliateOffer::query()->whereKey($preview->offer_id)->lockForUpdate()->firstOrFail();
            $agreement = AffiliateOfferAgreement::query()->whereKey($agreementId)->lockForUpdate()->firstOrFail();

            $this->authorizer->assertCanManage($agreementId, $actorReference);

            if ($agreement->status !== AgreementStatus::Proposed) {
                throw new InvalidArgumentException('Only proposed commercial agreements can be rejected.');
            }

            if (! $agreement->forceFill(['status' => AgreementStatus::Rejected, 'rejected_by' => $actorReference])->save()) {
                throw new RuntimeException('Commercial agreement rejection was cancelled.');
            }

            return $agreement->refresh();
        });
    }
}
