<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Enrollment\Api;

use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Data\SettlementResponsibility;
use Carbon\CarbonImmutable;

final readonly class AgreementTerms
{
    /**
     * @param  array<int, array<string, mixed>>|null  $volumeTiers
     */
    public function __construct(
        public string $agreementId,
        public int $version,
        public ?int $rateBaseBp,
        public ?int $rateFixedMinor,
        public ?int $networkFeeBp,
        public ?string $currency,
        public ?array $volumeTiers,
        public ?CarbonImmutable $startsAt,
        public ?CarbonImmutable $endsAt,
        public PayoutOperator $settlementOperator,
        public SettlementResponsibility $settlementResponsibility,
        public int $paymentTermsDays,
    ) {}

    /** @return array<string, mixed> */
    public function toSnapshot(): array
    {
        return [
            'id' => $this->agreementId,
            'version' => $this->version,
            'rate_base_bp' => $this->rateBaseBp,
            'rate_fixed_minor' => $this->rateFixedMinor,
            'network_fee_bp' => $this->networkFeeBp,
            'currency' => $this->currency,
            'volume_tiers' => $this->volumeTiers,
            'starts_at' => $this->startsAt?->toIso8601String(),
            'ends_at' => $this->endsAt?->toIso8601String(),
            'settlement_operator' => $this->settlementOperator->value,
            'settlement_responsibility' => $this->settlementResponsibility->value,
            'payment_terms_days' => $this->paymentTermsDays,
        ];
    }
}
