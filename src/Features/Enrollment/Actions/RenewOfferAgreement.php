<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Enrollment\Actions;

use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferAgreement;
use Carbon\CarbonImmutable;

final readonly class RenewOfferAgreement
{
    public function __construct(private ProposeOfferAgreement $propose) {}

    /**
     * @param  array<string, mixed>  $overrides
     */
    public function execute(string $agreementId, array $overrides = [], ?string $actorReference = null): AffiliateOfferAgreement
    {
        $source = AffiliateOfferAgreement::query()->whereKey($agreementId)->firstOrFail();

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
