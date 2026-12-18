<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers\Affiliates;

use AIArmada\AffiliateNetwork\AffiliateNetworkServiceProvider;
use AIArmada\AffiliateNetwork\Contracts\AffiliateIdentityResolver;
use AIArmada\AffiliateNetwork\Contracts\CreatorPayoutEvidenceReader;
use AIArmada\AffiliateNetwork\Contracts\ManagedProgramCommission;
use AIArmada\AffiliateNetwork\Contracts\ManagedProgramEnrollment;
use AIArmada\AffiliateNetwork\Contracts\ManagedPromotionCodes;
use AIArmada\AffiliateNetwork\Contracts\ManagedPromotionLinks;
use AIArmada\AffiliateNetwork\Contracts\NetworkLedger;
use AIArmada\AffiliateNetwork\Contracts\ProgramAttributionAuthority;
use AIArmada\AffiliateNetwork\Exceptions\AffiliatesNotInstalled;
use AIArmada\Affiliates\Contracts\AffiliateRemovalGuard;
use AIArmada\Affiliates\Contracts\MerchantIdentity;
use AIArmada\Affiliates\Contracts\MerchantLedger;
use AIArmada\Affiliates\Features\Attribution\Api\ExternalReferralAuthorization;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventIdentityClaims;
use AIArmada\Affiliates\Features\Attribution\Api\PromotionCodeAdministration;
use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkAdministration;
use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkReader;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionRuleCalculation;
use AIArmada\Affiliates\Features\Conversions\Api\AcceptedExternalConversionAuthorization;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionPricingContextReader;
use AIArmada\Affiliates\Features\Conversions\Api\OrderCommissionPipeline;
use AIArmada\Affiliates\Features\Conversions\Api\OrderLineBasisCalculation;
use AIArmada\Affiliates\Features\Conversions\Api\PriorAffiliateConversionReader;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAccessGuard;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Identity\Api\ConversionBeneficiaryReader;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutAllocationEvidence;
use AIArmada\Affiliates\Features\Programs\Api\MerchantCatalog;
use AIArmada\Affiliates\Features\Programs\Api\ProgramEnrollment;
use AIArmada\Affiliates\Features\Programs\Api\ProgramMembershipReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramReferenceReader;
use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\Orders\Events\CommissionAttributionRequired;
use Illuminate\Contracts\Foundation\Application;
use LogicException;

final class AffiliatesIntegration
{
    public static function register(Application $app): void
    {
        foreach ([MerchantIdentity::class, MerchantLedger::class, MerchantCatalog::class, AffiliateAccessGuard::class, AffiliateProfileReader::class, OrderCommissionPipeline::class, CommissionRuleCalculation::class, ConversionPricingContextReader::class, OrderLineBasisCalculation::class, PriorAffiliateConversionReader::class, ConversionBeneficiaryReader::class, ProgramEnrollment::class, ProgramMembershipReader::class, ProgramReferenceReader::class, TrackingLinkAdministration::class, TrackingLinkReader::class, PromotionCodeAdministration::class, MerchantEventIdentityClaims::class] as $contract) {
            if (! interface_exists($contract) || ! $app->bound($contract)) {
                throw AffiliatesNotInstalled::forFeature('explicit Affiliates integration');
            }
        }

        if (config('affiliate-network.checkout.enabled', false)
            && config('affiliate-network.checkout.listen_for_orders', true)
            && (! config('affiliates.features.commission_tracking.enabled', true)
                || ! class_exists(CommissionAttributionRequired::class)
                || ! interface_exists(CartManagerInterface::class))) {
            throw new LogicException('Integrated network checkout requires Affiliates commission tracking, Orders and Cart.');
        }

        $app->bind(AffiliateIdentityResolver::class, AffiliatesIdentityDriver::class);
        $app->bind(NetworkLedger::class, AffiliatesLedgerDriver::class);
        $app->bind(AcceptedExternalConversionAuthorization::class, AffiliateAcceptedExternalConversionAuthorization::class);
        $app->bind(ManagedProgramCommission::class, AffiliateManagedProgramCommission::class);
        $app->bind(PriorAffiliateConversionReader::class, NetworkPriorAffiliateConversionReader::class);
        $app->bind(ManagedProgramEnrollment::class, AffiliateManagedProgramEnrollment::class);
        $app->bind(ManagedPromotionCodes::class, AffiliateManagedPromotionCodes::class);
        $app->bind(ManagedPromotionLinks::class, AffiliateManagedPromotionLinks::class);
        $app->bind(ExternalReferralAuthorization::class, AffiliateExternalReferralAuthorization::class);
        $app->bind(ProgramAttributionAuthority::class, AffiliateProgramAttributionAuthority::class);
        $app->bind(AffiliateNetworkServiceProvider::LOCAL_READER_KEY, AffiliatesCatalogDriver::class);
        $app->tag([NetworkAffiliateRemovalGuard::class], AffiliateRemovalGuard::class);

        $app->bind(CreatorPayoutEvidenceReader::class, static fn ($app): AffiliatesPayoutEvidenceReader => new AffiliatesPayoutEvidenceReader($app->bound(PayoutAllocationEvidence::class) ? $app->make(PayoutAllocationEvidence::class) : PayoutAllocationEvidence::class));

        $app->extend(
            OrderCommissionPipeline::class,
            static fn (OrderCommissionPipeline $registration): OrderCommissionPipeline => new NetworkOrderCommissionPipeline($registration),
        );
    }
}
