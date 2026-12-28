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

final class AcceptOfferAgreement
{
    public function __construct(private readonly ?CommercialAgreementAuthorizer $authorizer = null) {}

    public function execute(string $agreementId, ?string $actorReference = null): AffiliateOfferAgreement
    {
        $actorReference = $actorReference === null ? null : mb_trim($actorReference);

        if ($actorReference === null || $actorReference === '' || $this->authorizer === null) {
            throw new AuthorizationException('Commercial agreement acceptance authority is not configured for an actor.');
        }

        if (mb_strlen($actorReference) > 255) {
            throw ValidationException::withMessages(['actor_reference' => 'The accepting actor reference must not exceed 255 characters.']);
        }

        $connection = (new AffiliateOfferAgreement)->getConnection();

        $preview = AffiliateOfferAgreement::query()->whereKey($agreementId)->firstOrFail();

        return $connection->transaction(function () use ($agreementId, $preview, $actorReference): AffiliateOfferAgreement {
            AffiliateOffer::query()->whereKey($preview->offer_id)->lockForUpdate()->firstOrFail();
            $agreement = AffiliateOfferAgreement::query()->whereKey($agreementId)->lockForUpdate()->firstOrFail();

            if ($agreement->offer_id !== $preview->offer_id) {
                throw new InvalidArgumentException('Commercial agreement offer identity changed during acceptance.');
            }

            if ($agreement->status !== AgreementStatus::Proposed) {
                throw new InvalidArgumentException('Only proposed commercial agreements can be accepted.');
            }

            if ($agreement->proposed_by === $actorReference) {
                throw new AuthorizationException('Commercial agreement acceptance requires the counterparty actor.');
            }

            $this->authorizer->assertCanAccept((string) $agreement->getKey(), $agreement->proposed_by, $actorReference);

            $now = CarbonImmutable::now();
            $effectiveStart = $agreement->starts_at !== null && $agreement->starts_at->gt($now) ? $agreement->starts_at : $now;

            if ($agreement->ends_at !== null && $agreement->ends_at->lte($effectiveStart)) {
                throw new InvalidArgumentException('Expired commercial agreements cannot be accepted.');
            }

            $acceptedVersions = AffiliateOfferAgreement::query()
                ->where('offer_id', $agreement->offer_id)
                ->where('affiliate_id', $agreement->affiliate_id)
                ->whereNotNull('accepted_at')
                ->orderByDesc('version')
                ->get();

            foreach ($acceptedVersions as $acceptedVersion) {
                if ($agreement->version <= $acceptedVersion->version) {
                    throw new InvalidArgumentException('Commercial agreements must be accepted in version and effective-time order.');
                }

                $acceptedStart = $acceptedVersion->effectiveStart();

                if ($acceptedStart !== null && ! $acceptedVersion->wasCancelledBeforeStart()
                    && $effectiveStart->lt($acceptedStart)) {
                    throw new InvalidArgumentException('Commercial agreements must be accepted in version and effective-time order.');
                }
            }

            $prior = AffiliateOfferAgreement::query()
                ->where('offer_id', $agreement->offer_id)
                ->where('affiliate_id', $agreement->affiliate_id)
                ->whereIn('status', [AgreementStatus::Accepted, AgreementStatus::Superseded])
                ->whereKeyNot($agreement->getKey())
                ->whereNull('superseded_by_id')
                ->orderByDesc('version')
                ->get();

            foreach ($prior as $accepted) {
                if (! $accepted->forceFill([
                    'status' => $effectiveStart->lte($now) ? AgreementStatus::Superseded : AgreementStatus::Accepted,
                    'superseded_by_id' => $agreement->getKey(),
                ])->save()) {
                    throw new RuntimeException('Prior commercial agreement supersession was cancelled.');
                }
            }

            if (! $agreement->forceFill([
                'status' => AgreementStatus::Accepted,
                'accepted_at' => $now,
                'accepted_by' => $actorReference,
            ])->save()) {
                throw new RuntimeException('Commercial agreement acceptance was cancelled.');
            }

            return $agreement->refresh();
        });
    }
}
