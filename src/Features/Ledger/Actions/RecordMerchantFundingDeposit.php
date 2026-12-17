<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Contracts\MerchantFundingVerifier;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantFundingMovement;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;
use LogicException;

final readonly class RecordMerchantFundingDeposit
{
    public function __construct(
        private SitesApi $sites,
        private ?MerchantFundingVerifier $verifier = null,
    ) {}

    public function execute(string $siteId, string $reference): MerchantFundingMovement
    {
        $reference = mb_trim($reference);

        if ($reference === '' || mb_strlen($reference) > 255) {
            throw new InvalidArgumentException('A verified merchant funding deposit reference is required.');
        }

        $site = $this->sites->findByIdUnscoped($siteId);

        if ($site !== null && OwnerScopeConfigFactory::fromConfig('affiliate-network.owner')->enabled) {
            $owner = OwnerContext::resolve();
            OwnerContext::assertResolvedOrExplicitGlobal($owner);

            if ($site->ownerType !== $owner?->getMorphClass() || (string) $site->ownerId !== (string) $owner?->getKey()) {
                throw new AuthorizationException('Merchant funding deposit belongs to a different owner.');
            }
        }

        $deposit = $site === null ? null : $this->verifier?->verify($site->id, $reference);

        if ($site === null || $this->verifier === null || $deposit === null || $deposit->siteId !== $site->id || $deposit->reference !== $reference || $deposit->amountMinor <= 0) {
            throw new InvalidArgumentException('Independent verified merchant funding deposit evidence is required.');
        }

        if (mb_trim($deposit->provider) === '' || mb_strlen($deposit->provider) > 255
            || mb_trim($deposit->transactionId) === '' || mb_strlen($deposit->transactionId) > 255
            || ! preg_match('/^[A-Z]{3}$/D', mb_strtoupper($deposit->currency))) {
            throw new InvalidArgumentException('Invalid verified merchant deposit identity or currency.');
        }

        if ($deposit->confirmedAt->isFuture()) {
            throw new InvalidArgumentException('Verified merchant funding deposit cannot be confirmed in the future.');
        }

        $connection = (new MerchantFundingMovement)->getConnection();

        try {
            return $connection->transaction(function () use ($siteId, $reference, $deposit, $connection): MerchantFundingMovement {
                $lockedSite = $this->sites->lockSiteUnscoped($siteId, spl_object_id($connection));

                if ($lockedSite === null) {
                    throw new InvalidArgumentException('Merchant funding deposit site does not exist.');
                }

                if (OwnerScopeConfigFactory::fromConfig('affiliate-network.owner')->enabled) {
                    $owner = OwnerContext::resolve();
                    OwnerContext::assertResolvedOrExplicitGlobal($owner);

                    if ($lockedSite->ownerType !== $owner?->getMorphClass() || (string) $lockedSite->ownerId !== (string) $owner?->getKey()) {
                        throw new AuthorizationException('Merchant funding deposit belongs to a different owner.');
                    }
                }

                $existing = MerchantFundingMovement::query()->withoutOwnerScope()->where('evidence_key', $deposit->key())->first();

                if ($existing !== null) {
                    if ($existing->site_id !== $lockedSite->id || $existing->currency !== mb_strtoupper($deposit->currency) || $existing->amount_minor !== $deposit->amountMinor || $existing->reference !== $reference) {
                        throw new InvalidArgumentException('Merchant funding deposit evidence conflicts with the recorded deposit.');
                    }

                    return $existing;
                }

                $currency = mb_strtoupper($deposit->currency);
                $siteCurrency = $lockedSite->budgetCurrency === null ? null : mb_strtoupper($lockedSite->budgetCurrency);

                if ($siteCurrency !== null && $siteCurrency !== $currency) {
                    throw new InvalidArgumentException('Merchant funding deposit currency does not match the site funding currency.');
                }

                $balance = (int) ($lockedSite->prepaidBalanceMinor ?? 0) + $deposit->amountMinor;
                $this->sites->adjustPrepaidBalance($lockedSite->id, $deposit->amountMinor);

                if ($siteCurrency === null) {
                    $this->sites->setFundingCurrency($lockedSite->id, $currency);
                }

                $movement = MerchantFundingMovement::create([
                    'site_id' => $lockedSite->id,
                    'currency' => $currency,
                    'type' => 'deposit',
                    'amount_minor' => $deposit->amountMinor,
                    'balance_after_minor' => $balance,
                    'reference' => $reference,
                    'evidence_key' => $deposit->key(),
                    'metadata' => ['provider' => $deposit->provider, 'transaction_id' => $deposit->transactionId, 'confirmed_at' => $deposit->confirmedAt->toIso8601String()],
                    'occurred_at' => $deposit->confirmedAt,
                ]);

                if (! $movement->exists) {
                    throw new LogicException('Merchant funding deposit persistence was cancelled.');
                }

                return $movement;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            throw new InvalidArgumentException('Merchant funding deposit evidence is already recorded.', previous: $exception);
        }
    }
}
