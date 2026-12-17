<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers\Affiliates;

use AIArmada\AffiliateNetwork\Contracts\CatalogReader;
use AIArmada\AffiliateNetwork\Data\CatalogProgramPage;
use AIArmada\AffiliateNetwork\Data\CatalogSubjectPage;
use AIArmada\AffiliateNetwork\Data\SiteCatalogEndpoint;
use AIArmada\AffiliateNetwork\Exceptions\OfferNotFoundException;
use AIArmada\Affiliates\Features\Programs\Api\MerchantCatalog;
use AIArmada\CommerceSupport\Support\OwnerContext;

final class AffiliatesCatalogDriver implements CatalogReader
{
    public function __construct(
        private readonly MerchantCatalog $catalog,
    ) {}

    public function snapshotPage(SiteCatalogEndpoint $site, string $programId, ?string $cursor = null, int $limit = 100): CatalogSubjectPage
    {
        $owner = OwnerContext::fromTypeAndId($site->ownerType, $site->ownerId);
        $snapshot = OwnerContext::withOwner($owner, fn () => $this->catalog->snapshotById($programId));

        if ($snapshot === null) {
            throw new OfferNotFoundException('Program not found for catalog snapshot.');
        }

        $envelope = OwnerContext::withOwner($owner, fn () => $this->catalog->subjectsPage($programId, $cursor, max(1, $limit)));

        if (! isset($envelope['data']) || ! is_array($envelope['data']) || ! array_is_list($envelope['data'])) {
            throw new OfferNotFoundException('Invalid paged Affiliates subjects payload.');
        }

        $next = $envelope['next_cursor'] ?? null;

        if ($next !== null && (! is_string($next) || mb_trim($next) === '')) {
            throw new OfferNotFoundException('Invalid Affiliates subjects continuation cursor.');
        }

        if (! is_bool($envelope['has_more'] ?? null) || ! is_bool($envelope['complete'] ?? null)) {
            throw new OfferNotFoundException('Invalid Affiliates catalog completeness flags.');
        }

        $hasMore = $envelope['has_more'];
        $complete = $envelope['complete'];
        $revision = $envelope['revision'] ?? null;
        $total = $envelope['total'] ?? null;

        if ($hasMore !== ($next !== null)) {
            throw new OfferNotFoundException('Affiliates subjects payload has inconsistent continuation evidence.');
        }

        if ($complete && $next !== null) {
            throw new OfferNotFoundException('Affiliates subjects payload is complete but has a continuation cursor.');
        }

        if (! is_string($revision) || mb_trim($revision) === '' || ! is_int($total) || $total < 0) {
            throw new OfferNotFoundException('Affiliates subjects payload does not attest revision and total.');
        }

        $snapshotRevision = $snapshot->payload['revision'] ?? null;

        if (! is_string($snapshotRevision) || $snapshotRevision !== $revision) {
            throw new OfferNotFoundException('Affiliates snapshot and subjects page revisions do not match.');
        }

        if (isset($snapshot->payload['subjects_total']) && $snapshot->payload['subjects_total'] !== $total) {
            throw new OfferNotFoundException('Affiliates snapshot and subjects page totals do not match.');
        }

        $payload = $snapshot->payload;
        $payload['revision'] = $revision;
        $payload['subjects_total'] = $total;
        $payload['subjects'] = $envelope['data'];
        $payload['complete'] = $complete;
        $payload['subjects_complete'] = $complete;
        $payload['has_more'] = $hasMore;
        $payload['next_cursor'] = $next;
        $payload['truncated'] = ! $complete && $next === null;

        return new CatalogSubjectPage($payload, $next, ! $complete && $next === null);
    }

    public function programIdsPage(SiteCatalogEndpoint $site, ?string $cursor = null, int $limit = 100): CatalogProgramPage
    {
        $owner = OwnerContext::fromTypeAndId($site->ownerType, $site->ownerId);
        $envelope = OwnerContext::withOwner($owner, fn () => $this->catalog->availableProgramsPage($cursor, max(1, $limit)));

        if (! isset($envelope['data']) || ! is_array($envelope['data']) || ! array_is_list($envelope['data'])) {
            throw new OfferNotFoundException('Invalid paged program list payload.');
        }

        $ids = [];

        foreach ($envelope['data'] as $row) {
            if (! is_array($row) || ! is_string($row['program_id'] ?? null) || $row['program_id'] === '' || in_array($row['program_id'], $ids, true)) {
                throw new OfferNotFoundException('Invalid paginated program identity.');
            }

            $ids[] = $row['program_id'];
        }

        $next = $envelope['next_cursor'] ?? null;

        if ($next !== null && (! is_string($next) || mb_trim($next) === '')) {
            throw new OfferNotFoundException('Invalid program list continuation cursor.');
        }

        if (! is_bool($envelope['has_more'] ?? null) || ! is_bool($envelope['complete'] ?? null)) {
            throw new OfferNotFoundException('Invalid Affiliates catalog completeness flags.');
        }

        $hasMore = $envelope['has_more'];
        $complete = $envelope['complete'];
        $revision = $envelope['revision'] ?? null;
        $total = $envelope['total'] ?? null;

        if ($hasMore !== ($next !== null)) {
            throw new OfferNotFoundException('Program list has inconsistent continuation evidence.');
        }

        if ($complete && $next !== null) {
            throw new OfferNotFoundException('Program list is complete but has a continuation cursor.');
        }

        if (! is_string($revision) || mb_trim($revision) === '' || ! is_int($total) || $total < 0) {
            throw new OfferNotFoundException('Program list payload does not attest revision and total.');
        }

        return new CatalogProgramPage($ids, $next, ! $complete && $next === null, $revision, $total, $complete);
    }
}
