<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Database\Factories;

use AIArmada\AffiliateNetwork\Data\AgreementStatus;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferAgreement;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<AffiliateOfferAgreement>
 */
class AffiliateOfferAgreementFactory extends Factory
{
    protected $model = AffiliateOfferAgreement::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'offer_id' => AffiliateOfferFactory::new(),
            'affiliate_id' => fn () => (string) Str::uuid(),
            'version' => 1,
            'status' => AgreementStatus::Proposed,
            'rate_base_bp' => 1500,
            'rate_fixed_minor' => null,
            'network_fee_bp' => null,
            'currency' => 'MYR',
            'volume_tiers' => null,
            'settlement_operator' => 'host-manual',
            'settlement_responsibility' => 'merchant',
            'payment_terms_days' => 0,
            'starts_at' => null,
            'ends_at' => null,
            'proposed_at' => CarbonImmutable::now(),
            'accepted_at' => null,
            'terminated_at' => null,
            'renewed_from_id' => null,
            'superseded_by_id' => null,
        ];
    }

    public function forOffer(AffiliateOffer $offer): static
    {
        return $this->state(fn (): array => ['offer_id' => $offer->getKey()]);
    }

    public function accepted(): static
    {
        return $this->state(fn (): array => [
            'status' => AgreementStatus::Accepted,
            'accepted_at' => CarbonImmutable::now(),
        ]);
    }
}
