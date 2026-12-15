<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Attribution\Queries;

use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\EnrollmentApi;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScope;
use Illuminate\Database\Eloquent\Builder;

final class ResolveOfferLinkQuery
{
    public function __construct(
        private readonly ManagedPromotionEligibility $managedEligibility,
        private readonly CatalogApi $catalog,
        private readonly EnrollmentApi $enrollments,
    ) {}

    public function byIdUnscoped(string $linkId): ?AffiliateOfferLink
    {
        return AffiliateOfferLink::query()
            ->withoutGlobalScopes()
            ->whereKey($linkId)
            ->first();
    }

    public function bySlug(string $slug): ?AffiliateOfferLink
    {
        return OwnerContext::withOwner(null, fn (): ?AffiliateOfferLink => $this->bySlugUnscoped($slug, true));
    }

    public function bySlugUnscoped(string $slug, bool $requireActive = false): ?AffiliateOfferLink
    {
        $query = $this->slugQuery($slug);

        if ($requireActive) {
            $query->where('is_active', true);
        }

        $link = $query->first();

        if ($link !== null && $link->canonical_tracking_link_id !== null
            && ($link->link_id === null || ! $this->managedEligibility->allows($link->offer_id, $link->affiliate_id, $link->canonical_tracking_link_id, $link->link_id))) {
            $link->is_active = false;
        }

        if ($requireActive && $link !== null) {
            $offer = $this->catalog->findOfferUnscoped($link->offer_id);

            if (! $link->is_active || $offer === null || ! $this->enrollments->allowsPromotionUnscoped($offer, $link->affiliate_id)
                || ($offer->managedProgramId !== null && $link->canonical_tracking_link_id === null)) {
                return null;
            }
        }

        return $link;
    }

    /**
     * @return Builder<AffiliateOfferLink>
     */
    private function slugQuery(string $slug): Builder
    {
        return AffiliateOfferLink::query()
            ->withoutGlobalScopes()
            ->whereHas('link', fn (Builder $query): Builder => $query
                ->withoutGlobalScope(OwnerScope::class)
                ->where('slug', $slug))
            ->with([
                'link' => fn ($query) => $query->withoutGlobalScope(OwnerScope::class),
            ]);
    }
}
