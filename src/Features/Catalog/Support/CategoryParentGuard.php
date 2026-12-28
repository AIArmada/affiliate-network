<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Catalog\Support;

use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOfferCategory;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

final class CategoryParentGuard
{
    public function validate(?string $parentId, ?AffiliateOfferCategory $category = null, bool $lock = false): void
    {
        if ($parentId === null || $parentId === '') {
            return;
        }

        if ($category !== null && $parentId === (string) $category->getKey()) {
            throw ValidationException::withMessages(['parent_id' => 'A category cannot be its own parent.']);
        }

        $parent = $this->findParent($parentId, $category, $lock);

        if ($parent === null) {
            throw ValidationException::withMessages(['parent_id' => 'The selected parent category is invalid.']);
        }

        if ($category !== null) {
            if ($parent->owner_type !== $category->owner_type || (string) $parent->owner_id !== (string) $category->owner_id) {
                throw ValidationException::withMessages(['parent_id' => 'The selected parent category is invalid.']);
            }

            $this->assertAcyclic($parent, $category, $lock);
        }
    }

    private function findParent(string $parentId, ?AffiliateOfferCategory $category, bool $lock): ?AffiliateOfferCategory
    {
        if ($category === null) {
            if (! OwnerScopeConfigFactory::forModelClass(AffiliateOfferCategory::class)->enabled) {
                return AffiliateOfferCategory::query()->whereKey($parentId)->first();
            }

            try {
                return OwnerWriteGuard::findOrFailForOwner(
                    AffiliateOfferCategory::class,
                    $parentId,
                    includeGlobal: false,
                );
            } catch (AuthorizationException | ModelNotFoundException) {
                return null;
            }
        }

        $query = AffiliateOfferCategory::query()->withoutOwnerScope()->whereKey($parentId);

        if ($lock) {
            $query->lockForUpdate();
        }

        $parent = $query->first();

        return $parent instanceof AffiliateOfferCategory ? $parent : null;
    }

    private function assertAcyclic(AffiliateOfferCategory $parent, AffiliateOfferCategory $category, bool $lock): void
    {
        $seen = [];
        $current = $parent;

        while (true) {
            $currentId = (string) $current->getKey();

            if ($currentId === (string) $category->getKey() || isset($seen[$currentId])) {
                throw ValidationException::withMessages(['parent_id' => 'The selected parent category creates a cycle.']);
            }

            $seen[$currentId] = true;

            if ($current->parent_id === null) {
                return;
            }

            $query = AffiliateOfferCategory::query()->withoutOwnerScope()->whereKey($current->parent_id);

            if ($lock) {
                $query->lockForUpdate();
            }

            $next = $query->first();

            if (! $next instanceof AffiliateOfferCategory
                || $next->owner_type !== $category->owner_type
                || (string) $next->owner_id !== (string) $category->owner_id) {
                throw ValidationException::withMessages(['parent_id' => 'The selected parent category is invalid.']);
            }

            $current = $next;
        }
    }
}
