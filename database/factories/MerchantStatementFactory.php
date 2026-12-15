<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Database\Factories;

use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantPayment;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * @extends Factory<MerchantStatement>
 */
class MerchantStatementFactory extends Factory
{
    protected $model = MerchantStatement::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $periodEnd = CarbonImmutable::now()->startOfMonth();

        return [
            'owner_type' => null,
            'owner_id' => null,
            'site_id' => AffiliateSiteFactory::new()->verified(),
            'statement_number' => fn () => 'MS-' . Str::upper(Str::random(10)),
            'status' => SettlementStatus::Draft,
            'currency' => 'MYR',
            'period_start' => $periodEnd->subMonth(),
            'period_end' => $periodEnd,
            'leg_count' => 0,
            'gross_revenue_minor' => 0,
            'commission_minor' => 0,
            'fee_minor' => 0,
            'payout_minor' => 0,
            'issued_at' => null,
            'due_at' => null,
            'paid_at' => null,
            'received_minor' => 0,
            'metadata' => null,
        ];
    }

    public function forSite(AffiliateSite $site): static
    {
        return $this->state(fn (array $attributes) => [
            'site_id' => $site->getKey(),
        ]);
    }

    public function draft(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => SettlementStatus::Draft,
            'issued_at' => null,
            'paid_at' => null,
        ]);
    }

    public function issued(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => SettlementStatus::Issued,
            'issued_at' => CarbonImmutable::now(),
            'due_at' => CarbonImmutable::now()->addDays(30),
            'paid_at' => null,
        ]);
    }

    public function paid(?string $reference = null): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => SettlementStatus::Paid,
            'commission_minor' => 1000,
            'issued_at' => CarbonImmutable::now()->subDays(10),
            'due_at' => CarbonImmutable::now()->addDays(20),
            'paid_at' => CarbonImmutable::now(),
            'received_minor' => fn (array $attributes): int => (int) $attributes['commission_minor'],
        ])->afterCreating(function (MerchantStatement $statement) use ($reference): void {
            $transactionId = Str::uuid()->toString();

            MerchantPayment::create([
                'statement_id' => $statement->id,
                'site_id' => $statement->site_id,
                'currency' => $statement->currency,
                'amount_minor' => $statement->commission_minor,
                'reference' => $reference ?? 'PAY-' . Str::upper(Str::random(8)),
                'provider' => 'test-provider',
                'transaction_id' => $transactionId,
                'confirmation_key' => hash('sha256', json_encode(['test-provider', $transactionId], JSON_THROW_ON_ERROR)),
                'confirmed_at' => $statement->paid_at,
            ]);
        });
    }

    public function void(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => SettlementStatus::Void,
        ]);
    }

    public function forOwner(Model $owner): static
    {
        return $this->state(fn (array $attributes) => [
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => $owner->getKey(),
        ]);
    }
}
