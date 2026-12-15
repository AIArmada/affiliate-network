<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Contracts\CreatorPaymentVerifier;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\CreatorPayment;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SiteRecord;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

final readonly class RecordCreatorPayment
{
    public function __construct(private SitesApi $sites, private ?CreatorPaymentVerifier $verifier = null) {}

    public function execute(string $legId, string $reference): CreatorPayment
    {
        $reference = mb_trim($reference);

        if (! Str::isUuid($legId) || $reference === '' || mb_strlen($reference) > 255) {
            throw new InvalidArgumentException('Creator payment requires a valid obligation and reference.');
        }

        $connection = (new NetworkConversionLeg)->getConnection();

        if ($connection !== (new CreatorPayment)->getConnection() || $connection !== (new MerchantStatement)->getConnection()) {
            throw new LogicException('Creator payment recording requires a shared database connection.');
        }

        $leg = NetworkConversionLeg::query()->withoutGlobalScopes()->findOrFail($legId);
        $site = $this->sites->findByIdUnscoped($leg->site_id ?? throw new InvalidArgumentException('Creator payment requires a merchant site.'));
        $this->assertSiteAccess($site);
        $this->assertOperator($leg);
        $existing = CreatorPayment::query()->withoutOwnerScope()->where('leg_id', $legId)->where('reference', $reference)->first();
        $payment = $existing === null && $leg->status === LegStatus::Posted
            ? $this->verifier?->verify($leg->toSnapshot(), $reference)
            : null;

        try {
            return $connection->transaction(function () use ($connection, $legId, $reference, $payment): CreatorPayment {
                $leg = NetworkConversionLeg::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($legId);
                $site = $this->sites->lockSiteUnscoped($leg->site_id ?? throw new InvalidArgumentException('Creator payment requires a merchant site.'), spl_object_id($connection));
                $this->assertSiteAccess($site);
                $this->assertOperator($leg);
                $existing = CreatorPayment::query()->withoutOwnerScope()->where('leg_id', $legId)->where('reference', $reference)->first();

                if ($existing !== null) {
                    if (! $existing->matchesLeg($leg)
                        || ($payment !== null && json_encode($payment, JSON_THROW_ON_ERROR) !== json_encode($existing->toEvidence(), JSON_THROW_ON_ERROR))) {
                        throw new InvalidArgumentException('Creator payment reference conflicts with the recorded evidence.');
                    }

                    return $existing;
                }

                if ($leg->status !== LegStatus::Posted || $site === null || ! $site->isVerified()
                    || $payment === null || $payment->reference !== $reference || ! $payment->matchesLeg($leg->toSnapshot())) {
                    throw new InvalidArgumentException('Independent creator payment confirmation matching a posted obligation is required.');
                }

                $net = $leg->payout_minor;
                $this->assertFunding($leg, $site);

                $adjustments = NetworkConversionLeg::query()->withoutGlobalScopes()
                    ->where('parent_leg_id', $legId)
                    ->whereNotNull('adjustment_sequence')
                    ->where('status', LegStatus::Posted)
                    ->orderBy('id')->lockForUpdate()->get();

                foreach ($adjustments as $adjustment) {
                    if ($adjustment->affiliate_id !== $leg->affiliate_id || $adjustment->site_id !== $leg->site_id
                        || $adjustment->payout_operator !== $leg->payout_operator || $adjustment->commission_currency !== $leg->commission_currency) {
                        throw new LogicException('Creator payment adjustment identity is inconsistent.');
                    }

                    $this->assertFunding($adjustment, $site);
                    $net += $adjustment->payout_minor;
                }

                $paid = 0;

                foreach (CreatorPayment::query()->withoutOwnerScope()->where('leg_id', $legId)->cursor() as $receipt) {
                    if (! $receipt->matchesLeg($leg) || $receipt->payer_reference !== $payment->payerReference) {
                        throw new InvalidArgumentException('Creator payment requires the same verified payer and valid prior receipts.');
                    }

                    $paid += $receipt->amount_minor;
                }

                if ($payment->amountMinor > $net - $paid) {
                    throw new InvalidArgumentException('Creator payment exceeds the outstanding obligation.');
                }

                $receipt = CreatorPayment::create([
                    'leg_id' => $legId,
                    'site_id' => $payment->siteId,
                    'affiliate_id' => $payment->affiliateId,
                    'payer_reference' => $payment->payerReference,
                    'provider' => $payment->provider,
                    'transaction_id' => $payment->transactionId,
                    'reference' => $reference,
                    'amount_minor' => $payment->amountMinor,
                    'currency' => $payment->currency,
                    'confirmation_key' => $payment->key(),
                    'confirmed_at' => $payment->confirmedAt,
                ]);

                if (! $receipt->exists) {
                    throw new LogicException('Creator payment evidence persistence was cancelled.');
                }

                return $receipt;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            throw new InvalidArgumentException('Creator payment confirmation is already allocated.', previous: $exception);
        }
    }

    private function assertSiteAccess(?SiteRecord $site): void
    {
        if ($site === null) {
            throw new InvalidArgumentException('Creator payment requires an existing merchant site.');
        }

        if (OwnerScopeConfigFactory::fromConfig('affiliate-network.owner')->enabled) {
            $owner = OwnerContext::resolve();
            OwnerContext::assertResolvedOrExplicitGlobal($owner);

            if ($site->ownerType !== $owner?->getMorphClass()
                || ($site->ownerId === null ? null : (string) $site->ownerId) !== ($owner === null ? null : (string) $owner->getKey())) {
                throw new AuthorizationException('Creator payment site belongs to a different owner.');
            }
        }
    }

    private function assertOperator(NetworkConversionLeg $leg): void
    {
        if ($leg->parent_leg_id !== null || $leg->payout_operator !== PayoutOperator::HostManual) {
            throw new InvalidArgumentException('Only host-manual root obligations can record creator payment evidence.');
        }
    }

    private function assertFunding(NetworkConversionLeg $leg, SiteRecord $site): void
    {
        if (! $site->requireSettledForPayout || $leg->payout_minor <= 0) {
            return;
        }

        $statement = $leg->statement_id === null ? null
            : MerchantStatement::query()->withoutGlobalScopes()->whereKey($leg->statement_id)->sharedLock()->first();

        if ($statement === null || $statement->site_id !== $site->id
            || $statement->currency !== $leg->commission_currency || ! $statement->hasConfirmedPayment()) {
            throw new InvalidArgumentException('Creator payment requires verified merchant cash settlement.');
        }
    }
}
