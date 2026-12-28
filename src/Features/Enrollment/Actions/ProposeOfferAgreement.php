<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Enrollment\Actions;

use AIArmada\AffiliateNetwork\Contracts\CommercialAgreementAuthorizer;
use AIArmada\AffiliateNetwork\Data\AgreementStatus;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Data\SettlementResponsibility;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferAgreement;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class ProposeOfferAgreement
{
    public function __construct(private readonly ?CommercialAgreementAuthorizer $authorizer = null) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(string $offerId, string $affiliateId, array $data, ?string $renewedFromId = null, ?string $actorReference = null): AffiliateOfferAgreement
    {
        $actorReference = $actorReference === null ? null : mb_trim($actorReference);

        if ($actorReference === null || $actorReference === '') {
            throw ValidationException::withMessages(['actor_reference' => 'A proposing actor reference is required.']);
        }

        if (mb_strlen($actorReference) > 255) {
            throw ValidationException::withMessages(['actor_reference' => 'The proposing actor reference must not exceed 255 characters.']);
        }

        if ($this->authorizer === null) {
            throw ValidationException::withMessages(['actor_reference' => 'Commercial agreement proposal authority is not configured.']);
        }

        $this->authorizer->assertCanPropose($offerId, $affiliateId, $actorReference);

        $validated = Validator::make($data, [
            'rate_base_bp' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'rate_fixed_minor' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'network_fee_bp' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000'],
            'currency' => ['sometimes', 'nullable', 'string', 'size:3'],
            'volume_tiers' => ['sometimes', 'nullable', 'array'],
            'volume_tiers.*.min_volume_minor' => ['required', 'integer', 'min:0'],
            'volume_tiers.*.rate_bp' => ['required', 'integer', 'min:0'],
            'volume_tiers.*.currency' => ['nullable', 'string', 'max:3'],
            'settlement_operator' => ['sometimes', Rule::enum(PayoutOperator::class)],
            'settlement_responsibility' => ['sometimes', Rule::enum(SettlementResponsibility::class)],
            'payment_terms_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ])->validate();

        if (is_string($validated['currency'] ?? null) && $validated['currency'] !== '') {
            $validated['currency'] = mb_strtoupper($validated['currency']);
        }

        if (isset($validated['volume_tiers']) && is_array($validated['volume_tiers'])) {
            $validated['volume_tiers'] = AffiliateOffer::normalizeVolumeTiers($validated['volume_tiers'], is_string($validated['currency'] ?? null) ? $validated['currency'] : null);
        }

        if (isset($validated['starts_at'], $validated['ends_at'])
            && CarbonImmutable::parse($validated['ends_at'])->lte(CarbonImmutable::parse($validated['starts_at']))) {
            throw ValidationException::withMessages(['ends_at' => 'Agreement expiry must be after its effective start.']);
        }

        $connection = (new AffiliateOfferAgreement)->getConnection();

        if ($connection !== (new AffiliateOffer)->getConnection()) {
            throw new RuntimeException('Commercial agreement proposals require a shared database connection.');
        }

        return $connection->transaction(function () use ($offerId, $affiliateId, $validated, $renewedFromId, $actorReference): AffiliateOfferAgreement {
            $offer = AffiliateOffer::query()->whereKey($offerId)->lockForUpdate()->firstOrFail();

            $this->authorizer->assertCanPropose($offerId, $affiliateId, $actorReference);

            if ($offer->managed_program_id !== null) {
                foreach (['rate_base_bp', 'rate_fixed_minor', 'volume_tiers', 'currency'] as $column) {
                    if (array_key_exists($column, $validated) && $validated[$column] !== null) {
                        throw ValidationException::withMessages([$column => 'Managed commission terms must be configured in the affiliate program.']);
                    }
                }
            }

            if ($renewedFromId !== null) {
                $source = Str::isUuid($renewedFromId)
                    ? AffiliateOfferAgreement::query()->whereKey($renewedFromId)->lockForUpdate()->first()
                    : null;

                $this->authorizer->assertCanManage($renewedFromId, $actorReference);

                if ($source === null
                    || $source->offer_id !== $offerId
                    || $source->affiliate_id !== $affiliateId
                    || $source->accepted_at === null
                    || in_array($source->status, [AgreementStatus::Proposed, AgreementStatus::Rejected], true)) {
                    throw ValidationException::withMessages(['renewed_from_id' => 'Renewal requires an accepted agreement for the same offer and affiliate.']);
                }
            }

            $version = (int) AffiliateOfferAgreement::query()
                ->withoutOwnerScope()
                ->where('offer_id', $offerId)
                ->where('affiliate_id', $affiliateId)
                ->max('version') + 1;

            $agreement = AffiliateOfferAgreement::create([
                'offer_id' => $offerId,
                'affiliate_id' => $affiliateId,
                'version' => $version,
                'status' => AgreementStatus::Proposed,
                'rate_base_bp' => $validated['rate_base_bp'] ?? null,
                'rate_fixed_minor' => $validated['rate_fixed_minor'] ?? null,
                'network_fee_bp' => $validated['network_fee_bp'] ?? $offer->network_fee_bp,
                'currency' => $validated['currency'] ?? $offer->currency,
                'volume_tiers' => $validated['volume_tiers'] ?? null,
                'settlement_operator' => $validated['settlement_operator'] ?? $offer->payout_operator,
                'settlement_responsibility' => $validated['settlement_responsibility'] ?? SettlementResponsibility::Merchant,
                'payment_terms_days' => (int) ($validated['payment_terms_days'] ?? 0),
                'starts_at' => isset($validated['starts_at']) ? CarbonImmutable::parse($validated['starts_at']) : null,
                'ends_at' => isset($validated['ends_at']) ? CarbonImmutable::parse($validated['ends_at']) : null,
                'proposed_at' => CarbonImmutable::now(),
                'renewed_from_id' => $renewedFromId,
                'notes' => $validated['notes'] ?? null,
                'proposed_by' => $actorReference,
            ]);

            if (! $agreement->exists) {
                throw new RuntimeException('Commercial agreement proposal persistence was cancelled.');
            }

            return $agreement;
        });
    }
}
