<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Contracts\ManagedProgramCommission;
use AIArmada\AffiliateNetwork\Exceptions\AffiliatesNotInstalled;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferRecord;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\EnrollmentApi;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SiteRecord;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class ResolveManagedCommission
{
    public function __construct(private EnrollmentApi $enrollments) {}

    /**
     * @param  array{lines: list<array<string, mixed>>, order_discount_minor: int, order_shipping_minor: int, subtotal_minor: int, customer_type: string|null, customer_id: string|null, order_owner_type: string|null, order_owner_id: string|null, renewal_of: string|null, subscription_reference: string|null, conversion_type: string, source_event_id: string|null, external_reference: string|null}|null  $pricingFacts
     * @return array{commission: int, feeBp: int, fee: int, payout: int, schedule: array<string, mixed>, grantId: string|null, agreement: array<string, mixed>|null, pricingContext: array<string, mixed>}
     */
    public function execute(OfferRecord $offer, SiteRecord $site, string $affiliateId, int $revenueMinor, string $currency, string $eventType, CarbonImmutable $occurredAt, bool $commit, int $connectionIdentity, ?array $pricingFacts = null): array
    {
        if (! app()->bound(ManagedProgramCommission::class)) {
            throw AffiliatesNotInstalled::forFeature('managed program commission');
        }

        $programId = $offer->managedProgramId ?? throw new InvalidArgumentException('A managed program reference is required.');
        $outcome = app(ManagedProgramCommission::class)->resolve($programId, $site->ownerType, $site->ownerId, $offer->subjectType, $offer->subjectKey, $affiliateId, $revenueMinor, $currency, $eventType, $occurredAt, $commit, $connectionIdentity, $offer->siteId, $offer->id, $offer->payoutOperator->value, $pricingFacts);
        $commission = $outcome['commission'];
        $terms = $this->enrollments->lockedAgreementForAcceptance($offer->id, $affiliateId, $occurredAt, $connectionIdentity);
        $termFeeBp = $terms !== null ? $terms->networkFeeBp : null;
        $feeBp = max(0, min(10000, $termFeeBp ?? $offer->networkFeeBp ?? (int) config('affiliate-network.fees.default_bp', 0)));
        $fee = min($commission, (int) round($commission * $feeBp / 10000));

        return ['commission' => $commission, 'feeBp' => $feeBp, 'fee' => $fee, 'payout' => $commission - $fee, 'schedule' => $outcome['schedule'], 'grantId' => $outcome['grantId'], 'agreement' => $terms?->toSnapshot(), 'pricingContext' => $outcome['pricingContext']];
    }
}
