<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Enrollment\Actions;

use AIArmada\AffiliateNetwork\Contracts\CommercialAgreementAuthorizer;
use AIArmada\AffiliateNetwork\Data\AgreementStatus;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferAgreement;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

final readonly class RenewOfferAgreement
{
    public function __construct(private ProposeOfferAgreement $propose, private readonly ?CommercialAgreementAuthorizer $authorizer = null) {}

    /**
     * @param  array<string, mixed>  $overrides
     */
    public function execute(string $agreementId, array $overrides = [], ?string $actorReference = null): AffiliateOfferAgreement
    {
        $actorReference = $actorReference === null ? null : mb_trim($actorReference);

        if ($actorReference === null || $actorReference === '' || $this->authorizer === null) {
            throw new AuthorizationException('Commercial agreement renewal authority is not configured for an actor.');
        }

        $this->authorizer->assertCanManage($agreementId, $actorReference);

        $source = AffiliateOfferAgreement::query()->whereKey($agreementId)->firstOrFail();

        $this->authorizer->assertCanManage($agreementId, $actorReference);

        if (in_array($source->status, [AgreementStatus::Proposed, AgreementStatus::Rejected], true)) {
            throw new InvalidArgumentException('Only accepted, superseded or terminated agreements can be renewed.');
        }

        $startInput = $overrides['starts_at'] ?? CarbonImmutable::now();
        $start = $startInput instanceof CarbonImmutable ? $startInput : CarbonImmutable::parse(is_string($startInput) ? $startInput : CarbonImmutable::now());
        $data = [
            'rate_base_bp' => $source->rate_base_bp,
            'rate_fixed_minor' => $source->rate_fixed_minor,
            'network_fee_bp' => $source->network_fee_bp,
            'currency' => $source->currency,
            'volume_tiers' => $source->volume_tiers,
            'settlement_operator' => $source->settlement_operator->value,
            'settlement_responsibility' => $source->settlement_responsibility->value,
            'payment_terms_days' => $source->payment_terms_days,
            'starts_at' => $start,
            'ends_at' => $overrides['ends_at'] ?? null,
            'notes' => $overrides['notes'] ?? $source->notes,
        ];

        $offer = $source->offer()->firstOrFail();

        if ($offer->getAttribute('managed_program_id') !== null) {
            unset($data['rate_base_bp'], $data['rate_fixed_minor'], $data['volume_tiers'], $data['currency']);
        }

        $data = array_merge($data, $overrides, ['starts_at' => $start]);

        return $this->propose->execute($source->offer_id, $source->affiliate_id, $data, (string) $source->getKey(), $actorReference);
    }
}
