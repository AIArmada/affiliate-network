<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Platform;

use AIArmada\AffiliateNetwork\Contracts\AffiliateIdentityResolver;
use AIArmada\AffiliateNetwork\Exceptions\AffiliateProfileRequired;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;

final readonly class AffiliateProfileGuard
{
    public function __construct(
        private AffiliateIdentityResolver $identities,
    ) {}

    public function assertCanWriteFor(string $affiliateId): void
    {
        if (
            (! OwnerScopeConfigFactory::forModelClass(RelatedModelResolver::resolve('site'))->enabled
                && ! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled)
            || ! $this->identities->requiresMerchantProfile()
            || $this->identities->hasMerchantProfile($affiliateId)
        ) {
            return;
        }

        throw new AffiliateProfileRequired;
    }

    public function lockForWrite(string $affiliateId, int $connectionIdentity): void
    {
        $this->assertCanWriteFor($affiliateId);
        $this->identities->lockForWrite($affiliateId, $connectionIdentity);
    }
}
