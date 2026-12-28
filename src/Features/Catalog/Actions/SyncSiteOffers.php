<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Catalog\Actions;

use AIArmada\AffiliateNetwork\Contracts\CatalogReader;
use AIArmada\AffiliateNetwork\Data\OfferSource;
use AIArmada\AffiliateNetwork\Data\OfferStatus;
use AIArmada\AffiliateNetwork\Data\OfferVisibility;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Data\SiteSyncStatus;
use AIArmada\AffiliateNetwork\Events\OfferCatalogChanged;
use AIArmada\AffiliateNetwork\Exceptions\AffiliatesNotInstalled;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SiteRecord;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\CommerceSupport\Drivers\Http\PinnedHttpClient;
use AIArmada\CommerceSupport\Support\AbsoluteHttpUrl;
use AIArmada\CommerceSupport\Support\CanonicalJson;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\PublicHttpUrlGuard;
use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class SyncSiteOffers
{
    public function __construct(
        private readonly CreateOffer $createOffer,
        private readonly UpdateOffer $updateOffer,
        private readonly SyncOfferCreatives $syncCreatives,
        private readonly SitesApi $sites,
        private readonly PublicHttpUrlGuard $urlGuard,
        private readonly PinnedHttpClient $http,
    ) {}

    /**
     * @return array{programs: int, created: int, updated: int, skipped: int, locked: int, failed: int, archived: int, incomplete: bool, pages: int}
     */
    public function execute(SiteRecord $site, ?string $programId = null): array
    {
        $owner = OwnerContext::fromTypeAndIdOrFail($site->ownerType, $site->ownerId);

        return OwnerContext::withOwner($owner, function () use ($site, $programId): array {
            return $programId !== null && $programId !== ''
                ? $this->sync($site, $programId)
                : $this->syncAll($site);
        });
    }

    /**
     * @return array{programs: int, created: int, updated: int, skipped: int, locked: int, failed: int, archived: int, incomplete: bool, pages: int}
     */
    private function sync(SiteRecord $site, string $programId): array
    {
        $generation = $this->sites->beginSyncGeneration($site->id);

        try {
            $result = $this->syncProgram($site, $programId, $generation);
        } catch (Throwable $exception) {
            $this->recordGenerationStatus($site, $generation, SiteSyncStatus::Failed, false);

            throw $exception;
        }

        $partial = $result['failed'] > 0 || $result['incomplete'];

        if (! $this->recordGenerationStatus($site, $generation, $partial ? SiteSyncStatus::Partial : SiteSyncStatus::Ok, false)) {
            $result['failed'] = max(1, $result['failed']);
            $result['incomplete'] = true;
        }

        return ['programs' => 0] + $result;
    }

    /**
     * @return array{programs: int, created: int, updated: int, skipped: int, locked: int, failed: int, archived: int, incomplete: bool, pages: int}
     */
    private function syncAll(SiteRecord $site): array
    {
        $generation = $this->sites->beginSyncGeneration($site->id);
        $total = ['programs' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'locked' => 0, 'failed' => 0, 'archived' => 0, 'incomplete' => false, 'pages' => 0];
        $maxPrograms = max(1, (int) config('affiliate-network.sync.max_programs', 100));
        $maxPages = max(1, (int) config('affiliate-network.sync.max_pages', 100));
        $programIds = [];
        $listRevision = null;
        $listTotal = null;
        $lastPageComplete = false;

        try {
            $reader = $this->readerFor($site);
            $cursor = null;
            $pages = 0;
            $seenCursors = [];

            do {
                if ($pages >= $maxPages) {
                    $total['incomplete'] = true;

                    break;
                }

                $remaining = $maxPrograms - count($programIds);

                if ($remaining <= 0) {
                    if ($cursor !== null) {
                        $total['incomplete'] = true;
                    }

                    break;
                }

                if ($cursor !== null) {
                    if (isset($seenCursors[$cursor])) {
                        throw new InvalidArgumentException('Catalog program continuation cursor repeated across pages.');
                    }

                    $seenCursors[$cursor] = true;
                }

                $page = $reader->programIdsPage($site->toCatalogEndpoint(), $cursor, $remaining);
                $pages++;
                $lastPageComplete = $page->complete;

                if (($page->nextCursor !== null && mb_trim($page->nextCursor) === '')
                    || ($page->complete && ($page->nextCursor !== null || $page->truncated))
                    || ($page->revision !== null && mb_trim($page->revision) === '')
                    || ($page->total !== null && $page->total < 0)) {
                    throw new InvalidArgumentException('Invalid catalog program completeness evidence.');
                }

                if ($pages === 1) {
                    $listRevision = $page->revision;
                    $listTotal = $page->total;
                } elseif ($listRevision !== $page->revision || $listTotal !== $page->total) {
                    throw new InvalidArgumentException('Catalog program list evidence changed across pages.');
                }

                if (count($page->programIds) > $remaining) {
                    throw new InvalidArgumentException('Catalog program page exceeds the requested limit.');
                }

                foreach ($page->programIds as $programId) {
                    if (in_array($programId, $programIds, true)) {
                        throw new InvalidArgumentException('Catalog program list contains duplicate program identity.');
                    }

                    $programIds[] = $programId;
                }

                if ($page->truncated) {
                    $total['incomplete'] = true;

                    break;
                }

                $cursor = $page->nextCursor;

                if ($cursor === null && ! $page->complete) {
                    $total['incomplete'] = true;
                }

                if ($cursor !== null && count($programIds) >= $maxPrograms) {
                    $total['incomplete'] = true;
                }
            } while ($cursor !== null);

            if (! $lastPageComplete) {
                $total['incomplete'] = true;
            }

            if ($listTotal !== null && count($programIds) !== $listTotal) {
                $total['incomplete'] = true;
            }
        } catch (Throwable $exception) {
            Log::warning('affiliate-network.sync.program_list_failed', [
                'site_id' => $site->id,
                'message' => $exception->getMessage(),
            ]);

            $total['failed'] = 1;
            $this->recordGenerationStatus($site, $generation, SiteSyncStatus::Failed, true);

            if ($exception instanceof AffiliatesNotInstalled) {
                throw $exception;
            }

            return $total;
        }

        $attempted = 0;

        foreach ($programIds as $programId) {
            $attempted++;

            try {
                $result = $this->syncProgram($site, $programId, $generation);
            } catch (Throwable $exception) {
                Log::warning('affiliate-network.sync.program_failed', [
                    'site_id' => $site->id,
                    'program_id' => $programId,
                    'message' => $exception->getMessage(),
                ]);

                $total['failed']++;

                continue;
            }

            $total['programs']++;
            $total['created'] += $result['created'];
            $total['updated'] += $result['updated'];
            $total['skipped'] += $result['skipped'];
            $total['locked'] += $result['locked'];
            $total['failed'] += $result['failed'];
            $total['archived'] += $result['archived'];
            $total['pages'] += $result['pages'];
            $total['incomplete'] = $total['incomplete'] || $result['incomplete'];
        }

        if (! $total['incomplete'] && $total['failed'] === 0) {
            $source = $site->catalogUrl !== null && $site->catalogUrl !== '' ? 'remote' : 'local';
            $column = $source === 'local' ? 'managed_program_id' : 'external_program_id';
            $opposing = $source === 'local' ? 'external_program_id' : 'managed_program_id';
            $knownProgramIds = $programIds === [] ? ['00000000-0000-0000-0000-000000000000'] : $programIds;
            $obsolete = AffiliateOffer::query()
                ->where('site_id', $site->id)
                ->where('source', OfferSource::Mirrored)
                ->where(function (Builder $query) use ($column, $opposing, $knownProgramIds): void {
                    $query->whereNotNull($opposing)
                        ->orWhere(function (Builder $current) use ($column, $knownProgramIds): void {
                            $current->whereNotNull($column)->whereNotIn($column, $knownProgramIds);
                        });
                })
                ->get()
                ->all();
            $archiveResult = $this->archiveOffers($site, $obsolete, 'program_catalog_removed', $generation);
            $total['archived'] += $archiveResult['archived'];
            $total['failed'] += $archiveResult['failed'];
        }

        $status = match (true) {
            $total['failed'] > 0 && $total['programs'] === 0 && $attempted > 0 => SiteSyncStatus::Failed,
            $total['failed'] > 0 || $total['incomplete'] => SiteSyncStatus::Partial,
            default => SiteSyncStatus::Ok,
        };

        if (! $this->recordGenerationStatus($site, $generation, $status, true)) {
            $total['failed'] = max(1, $total['failed']);
            $total['incomplete'] = true;
        }

        return $total;
    }

    private function recordGenerationStatus(SiteRecord $site, int $generation, SiteSyncStatus $status, bool $siteWide): bool
    {
        $connection = (new AffiliateOffer)->getConnection();

        try {
            $connection->transaction(function () use ($site, $generation, $status, $siteWide, $connection): void {
                $this->sites->assertSyncGeneration($site->id, $generation, spl_object_id($connection));
                $this->sites->recordSyncStatus($site->id, $status, $siteWide);
            });
        } catch (Throwable $exception) {
            Log::warning('affiliate-network.sync.status_failed', [
                'site_id' => $site->id,
                'message' => $exception->getMessage(),
            ]);

            return false;
        }

        return true;
    }

    /**
     * @return array{created: int, updated: int, skipped: int, locked: int, failed: int, archived: int, incomplete: bool, pages: int}
     */
    private function syncProgram(SiteRecord $site, string $programId, int $generation): array
    {
        $reader = $this->readerFor($site);
        $source = $site->catalogUrl !== null && $site->catalogUrl !== '' ? 'remote' : 'local';
        $maxSubjects = max(1, (int) config('affiliate-network.sync.max_subjects', 500));
        $pageSize = max(1, (int) config('affiliate-network.sync.page_size', 100));
        $maxPages = max(1, (int) config('affiliate-network.sync.max_pages', 100));
        $cursor = null;
        $subjects = [];
        $snapshot = null;
        $pages = 0;
        $incomplete = false;
        $seenCursors = [];
        $revision = null;
        $subjectTotal = null;

        do {
            if ($pages >= $maxPages) {
                $incomplete = true;

                break;
            }

            $remaining = $maxSubjects - count($subjects);

            if ($remaining <= 0) {
                $incomplete = true;

                break;
            }

            if ($cursor !== null) {
                if (isset($seenCursors[$cursor])) {
                    throw new InvalidArgumentException('Catalog continuation cursor repeated across pages.');
                }

                $seenCursors[$cursor] = true;
            }

            $page = $reader->snapshotPage($site->toCatalogEndpoint(), $programId, $cursor, min($pageSize, $remaining));
            $pages++;
            $payload = $page->snapshot;

            if (($payload['program_id'] ?? null) !== $programId) {
                throw new InvalidArgumentException('Catalog page program identity does not match the requested program.');
            }

            $pageRevision = $payload['revision'] ?? $payload['catalog_revision'] ?? null;

            $pageTotal = $payload['subjects_total'] ?? null;

            foreach (['complete', 'subjects_complete', 'has_more', 'truncated', 'incomplete'] as $flag) {
                if (array_key_exists($flag, $payload) && ! is_bool($payload[$flag])) {
                    throw new InvalidArgumentException('Invalid catalog subject completeness flag.');
                }
            }

            if (($pageRevision !== null && (! is_string($pageRevision) || mb_trim($pageRevision) === ''))
                || ($pageTotal !== null && (! is_int($pageTotal) || $pageTotal < 0))
                || (isset($payload['revision'], $payload['catalog_revision']) && $payload['revision'] !== $payload['catalog_revision'])
                || ($page->nextCursor !== null && mb_trim($page->nextCursor) === '')
                || ($page->nextCursor !== null && (($payload['complete'] ?? false) === true || ($payload['subjects_complete'] ?? false) === true || ($payload['has_more'] ?? true) === false))
                || ($page->nextCursor === null && ($payload['has_more'] ?? false) === true)) {
                throw new InvalidArgumentException('Invalid catalog subject completeness evidence.');
            }

            $affirmative = ($payload['complete'] ?? false) === true || ($payload['subjects_complete'] ?? false) === true;

            if ($affirmative && ($page->truncated || ($payload['truncated'] ?? false) === true
                || ($payload['incomplete'] ?? false) === true || ($payload['complete'] ?? true) === false
                || ($payload['subjects_complete'] ?? true) === false)) {
                throw new InvalidArgumentException('Conflicting catalog subject completeness evidence.');
            }

            if (($payload['truncated'] ?? false) === true || ($payload['incomplete'] ?? false) === true
                || ($page->nextCursor === null && ! $affirmative)) {
                $incomplete = true;
            }

            if ($pages === 1) {
                $revision = $pageRevision;
                $subjectTotal = $pageTotal;
            } elseif ($pageRevision !== $revision || $pageTotal !== $subjectTotal) {
                throw new InvalidArgumentException('Catalog revision changed across pages.');
            }

            if (! is_array($payload['subjects'] ?? null) || ! array_is_list($payload['subjects'])) {
                throw new InvalidArgumentException('Catalog page subjects must be a list.');
            }

            $pageSubjects = $payload['subjects'];

            if (count($pageSubjects) > min($pageSize, $remaining)) {
                throw new InvalidArgumentException('Catalog subject page exceeds the requested limit.');
            }

            $snapshot ??= $payload;
            $subjects = array_merge($subjects, $pageSubjects);

            if ($page->truncated) {
                $incomplete = true;

                break;
            }

            $cursor = $page->nextCursor;

            if ($cursor !== null && count($subjects) >= $maxSubjects) {
                $incomplete = true;

                break;
            }
        } while ($cursor !== null);

        if ($snapshot === null) {
            $snapshot = ['program_id' => $programId, 'subjects' => []];
        }

        if (! $incomplete && is_int($snapshot['subjects_total'] ?? null) && count($subjects) !== $snapshot['subjects_total']) {
            throw new InvalidArgumentException('Catalog subject count does not match the authoritative total.');
        }

        $subjectKeys = [];

        foreach ($subjects as $subject) {
            if (! is_array($subject) || ! is_string($subject['subject_key'] ?? null) || $subject['subject_key'] === '' || $subject['subject_key'] !== mb_trim($subject['subject_key'])) {
                throw new InvalidArgumentException('Catalog subject is missing a stable subject key.');
            }

            $key = $subject['subject_key'];

            if (isset($subjectKeys[$key])) {
                throw new InvalidArgumentException('Catalog snapshot contains duplicate subject identity.');
            }

            $subjectKeys[$key] = true;
        }

        $existingBySubject = $this->existingBySubject($site, $programId, $source);
        $seen = [];
        $created = $updated = $skipped = $locked = $failed = $archived = 0;

        foreach ($subjects as $subject) {
            $subjectKey = (string) $subject['subject_key'];
            $seen[$subjectKey] = true;

            try {
                $url = $this->validatedSubjectUrl($site, $snapshot, $subject, $source);
                $result = (new AffiliateOffer)->getConnection()->transaction(function () use ($site, $programId, $snapshot, $subject, $source, $existingBySubject, $generation, $url): array {
                    $this->sites->assertSyncGeneration($site->id, $generation, spl_object_id((new AffiliateOffer)->getConnection()));

                    return $this->syncSubject($site, $programId, $snapshot, $subject, $source, $existingBySubject, $url);
                });
            } catch (Throwable $exception) {
                Log::warning('affiliate-network.sync.subject_failed', [
                    'site_id' => $site->id,
                    'program_id' => $programId,
                    'subject_key' => $subjectKey,
                    'message' => $exception->getMessage(),
                ]);

                $failed++;

                continue;
            }

            match ($result['status']) {
                'created' => $created++,
                'updated' => $updated++,
                'locked' => $locked++,
                default => $skipped++,
            };

            if ($result['changed'] !== [] && $result['offer'] instanceof AffiliateOffer) {
                $this->dispatchChanged($site, $result['offer'], $result['changed']);
            }
        }

        if (! $incomplete && $failed === 0) {
            $obsolete = array_values(array_diff_key($existingBySubject, $seen));
            $archiveResult = $this->archiveOffers($site, $obsolete, 'catalog_removed', $generation, $programId);
            $archived += $archiveResult['archived'];
            $failed += $archiveResult['failed'];
        }

        return [
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'locked' => $locked,
            'failed' => $failed,
            'archived' => $archived,
            'incomplete' => $incomplete,
            'pages' => $pages,
        ];
    }

    /** @param list<string> $changed */
    /**
     * @param  array<int, AffiliateOffer>  $offers
     * @return array{archived: int, failed: int}
     */
    private function archiveOffers(SiteRecord $site, array $offers, string $reason, int $generation, ?string $programId = null): array
    {
        $archived = 0;
        $failed = 0;

        foreach ($offers as $offer) {
            if ($offer->source->value === 'manual') {
                continue;
            }

            try {
                $removed = (new AffiliateOffer)->getConnection()->transaction(function () use ($offer, $programId, $site, $reason, $generation): ?AffiliateOffer {
                    $this->sites->assertSyncGeneration($site->id, $generation, spl_object_id((new AffiliateOffer)->getConnection()));

                    $lockedOffer = AffiliateOffer::query()->whereKey($offer->getKey())->lockForUpdate()->firstOrFail();

                    if ($lockedOffer->source->value === 'manual' || $lockedOffer->status === OfferStatus::Archived) {
                        return null;
                    }

                    $metadata = is_array($lockedOffer->metadata) ? $lockedOffer->metadata : [];
                    $metadata['catalog_removed_at'] = CarbonImmutable::now()->toIso8601String();
                    $metadata['catalog_removed_reason'] = $reason;
                    $metadata['catalog_previous_status'] = $lockedOffer->status->value;

                    if ($programId !== null) {
                        $metadata['catalog_program_id'] = $programId;
                    }

                    return $this->updateOffer->execute($lockedOffer, [
                        'status' => OfferStatus::Archived,
                        'metadata' => $metadata,
                    ], fromCatalogSync: true);
                });

                if ($removed !== null && $removed->status === OfferStatus::Archived && (bool) ($removed->metadata['catalog_removed_at'] ?? false)) {
                    $archived++;
                    $this->dispatchChanged($site, $removed, ['status', 'availability']);
                }
            } catch (Throwable $exception) {
                Log::warning('affiliate-network.sync.archive_failed', [
                    'site_id' => $site->id,
                    'program_id' => $programId,
                    'offer_id' => $offer->id,
                    'message' => $exception->getMessage(),
                ]);

                $failed++;
            }
        }

        return ['archived' => $archived, 'failed' => $failed];
    }

    /** @param list<string> $changed */
    private function dispatchChanged(SiteRecord $site, AffiliateOffer $offer, array $changed): void
    {
        event(new OfferCatalogChanged(
            offerId: (string) $offer->getKey(),
            siteId: $site->id,
            name: (string) $offer->name,
            status: $offer->status->value,
            changes: array_values(array_unique($changed)),
            occurredAt: CarbonImmutable::now()->toIso8601String(),
            ownerType: $site->ownerType,
            ownerId: $site->ownerId,
        ));
    }

    private function readerFor(SiteRecord $site): CatalogReader
    {
        if ($site->catalogUrl !== null && $site->catalogUrl !== '') {
            if (! app()->bound(CatalogReader::class)) {
                throw AffiliatesNotInstalled::forFeature('remote catalog sync');
            }
        } elseif (! app()->bound('affiliate-network.catalog.local-reader')) {
            throw AffiliatesNotInstalled::forFeature('local catalog sync');
        }

        $reader = $site->catalogUrl !== null && $site->catalogUrl !== ''
            ? app(CatalogReader::class)
            : app('affiliate-network.catalog.local-reader');

        if (! $reader instanceof CatalogReader) {
            throw AffiliatesNotInstalled::forFeature('catalog sync');
        }

        return $reader;
    }

    /**
     * @return array<string, AffiliateOffer>
     */
    private function existingBySubject(SiteRecord $site, string $programId, string $source): array
    {
        if ($programId === '') {
            return [];
        }

        return AffiliateOffer::query()
            ->where('site_id', $site->id)
            ->where($source === 'local' ? 'managed_program_id' : 'external_program_id', $programId)
            ->get()
            ->keyBy(static fn (AffiliateOffer $offer): string => (string) $offer->subject_key)
            ->all();
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $subject
     */
    private function validatedSubjectUrl(SiteRecord $site, array $snapshot, array $subject, string $source): ?string
    {
        $rawUrl = $this->resolveField($subject['url'] ?? null, $snapshot['url'] ?? null);

        if (is_string($rawUrl)) {
            $trimmedUrl = mb_trim($rawUrl);

            if (str_starts_with($trimmedUrl, '/') && ! str_starts_with($trimmedUrl, '//')) {
                $rawUrl = 'https://' . $site->domain . $trimmedUrl;
            }
        }

        $url = $this->absoluteHttpUrl($rawUrl);
        if (is_string($rawUrl) && mb_trim($rawUrl) !== '') {
            if ($url === null && $source === 'remote') {
                throw new InvalidArgumentException('Catalog subject destination URL is invalid.');
            }

            if ($url !== null) {
                $this->urlGuard->assertAllowed($url);

                if ($source === 'remote' && (bool) config('affiliate-network.sync.verify_destinations', true)) {
                    $target = $this->urlGuard->validate($url);

                    try {
                        $response = $this->http->send(
                            method: 'GET',
                            target: $target,
                            headers: ['Accept' => 'text/html,application/xhtml+xml,application/json'],
                            connectTimeout: max(1, (int) config('affiliate-network.http.connect_timeout_seconds', 3)),
                            timeout: max(1, (int) config('affiliate-network.http.timeout_seconds', 5)),
                            attempts: 1,
                        );
                    } catch (Throwable $exception) {
                        throw new InvalidArgumentException('Catalog subject destination is unavailable: ' . $exception->getMessage(), previous: $exception);
                    }

                    if (! $response->successful()) {
                        throw new InvalidArgumentException(sprintf('Catalog subject destination is unavailable (HTTP %d).', $response->status()));
                    }
                }
            }
        }

        return $url;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $subject
     * @param  array<string, AffiliateOffer>  $existingBySubject
     * @return array{status: string, changed: list<string>, offer: AffiliateOffer|null}
     */
    private function syncSubject(SiteRecord $site, string $programId, array $snapshot, array $subject, string $source, array $existingBySubject, ?string $url): array
    {
        $subjectKey = is_scalar($subject['subject_key'] ?? null) ? (string) $subject['subject_key'] : '';
        $effective = is_array($subject['effective'] ?? null) ? $subject['effective'] : [];
        $title = $this->resolveField($subject['title'] ?? null, $snapshot['title'] ?? null);
        $currency = $this->resolveField($subject['currency'] ?? null, $snapshot['currency'] ?? null);

        if ($subjectKey === '') {
            throw new InvalidArgumentException('Catalog subject is missing a stable subject key.');
        }

        $extras = is_array($snapshot['variable_extras'] ?? null) ? $snapshot['variable_extras'] : [];
        $volumeTiers = $extras['volume_tiers'] ?? null;
        $promotions = $extras['promotions'] ?? null;

        $checksum = sha1(json_encode(CanonicalJson::normalize([
            'effective' => $effective,
            'title' => $title,
            'url' => $url,
            'currency' => $currency,
            'cookie_days' => $snapshot['cookie_days'] ?? null,
            'volume_tiers' => $volumeTiers,
            'active_promotions' => $promotions,
        ]), JSON_THROW_ON_ERROR));

        $creatives = $this->syncCreatives->normalize($snapshot['creatives'] ?? null);
        $creativesChecksum = hash('sha256', json_encode(CanonicalJson::normalize($creatives), JSON_THROW_ON_ERROR));

        $existing = isset($existingBySubject[$subjectKey])
            ? AffiliateOffer::query()->whereKey($existingBySubject[$subjectKey]->getKey())->lockForUpdate()->firstOrFail()
            : null;

        $restoreStatus = null;

        if ($existing instanceof AffiliateOffer && $existing->source->value !== 'manual' && $existing->status === OfferStatus::Archived && is_array($existing->metadata) && isset($existing->metadata['catalog_removed_at'])) {
            $previousStatus = OfferStatus::tryFrom((string) ($existing->metadata['catalog_previous_status'] ?? ''));
            $restoreStatus = $previousStatus === OfferStatus::Published ? OfferStatus::Published : OfferStatus::Draft;
        }

        if ($existing instanceof AffiliateOffer && $existing->source_checksum === $checksum) {
            $restored = null;

            if ($restoreStatus !== null) {
                $metadata = (array) $existing->metadata;
                unset($metadata['catalog_removed_at'], $metadata['catalog_removed_reason'], $metadata['catalog_previous_status'], $metadata['catalog_program_id']);
                $existing = $this->updateOffer->execute($existing, [
                    'status' => $restoreStatus,
                    'archived_at' => null,
                    'metadata' => $metadata,
                ], fromCatalogSync: true);
                $restored = ['status', 'availability'];
            } elseif ($existing->creatives_checksum === $creativesChecksum) {
                return ['status' => 'skipped', 'changed' => [], 'offer' => $existing];
            }

            $this->syncCreatives->execute($existing, $creatives);
            if (! $existing->forceFill(['creatives_checksum' => $creativesChecksum])->save()) {
                throw new RuntimeException('Offer creative checksum persistence was cancelled.');
            }

            return ['status' => 'updated', 'changed' => $restored ?? ['creatives'], 'offer' => $existing->refresh()];
        }

        $programSuffix = mb_substr((string) str_replace('-', '', $programId), 0, 8);
        $commissionType = (string) ($effective['commission_type'] ?? 'percentage');

        $incomingRates = [
            'rate_base_bp' => $commissionType === 'fixed' ? null : (int) ($effective['rate_bp'] ?? 0),
            'rate_fixed_minor' => $commissionType === 'fixed' ? (int) ($effective['fixed_minor'] ?? 0) : null,
            'currency' => is_string($currency) ? $currency : null,
            'cookie_days' => $snapshot['cookie_days'] ?? null,
            'volume_tiers' => AffiliateOffer::normalizeVolumeTiers(
                is_array($volumeTiers) ? $volumeTiers : null,
                is_string($currency) ? $currency : null,
            ),
            'active_promotions' => $promotions,
        ];

        $data = [
            'name' => mb_substr((string) ($title ?? $subjectKey), 0, 255),
            'slug' => Str::slug((string) ($subject['subject_type'] ?? 'item') . '-' . $subjectKey . '-' . $programSuffix),
            'description' => null,
            'status' => OfferStatus::Draft,
            'visibility' => OfferVisibility::Public,
            'source' => 'mirrored',
            'landing_url' => $url,
            'source_url' => $url,
            'managed_program_id' => $source === 'local' ? $programId : null,
            'external_program_id' => $source === 'remote' ? $programId : null,
            'subject_type' => $subject['subject_type'] ?? null,
            'subject_key' => $subjectKey,
            'source_checksum' => $checksum,
            'creatives_checksum' => $creativesChecksum,
            'last_synced_at' => CarbonImmutable::now(),
            'metadata' => [
                'subject' => $subject,
                'catalog_source' => $source,
                'catalog_version' => $snapshot['version'] ?? null,
            ],
        ] + $incomingRates;

        if ($existing instanceof AffiliateOffer) {
            $before = new AffiliateOffer;
            $before->setRawAttributes($existing->getRawOriginal(), true);
            unset($data['status'], $data['visibility'], $data['slug'], $data['description']);

            if ($restoreStatus !== null) {
                $data['status'] = $restoreStatus;
                $data['archived_at'] = null;
            }

            if ($existing->source->value === 'manual') {
                unset($data['source']);

                if (self::ratesDiffer($existing, $incomingRates)) {
                    foreach (array_keys($incomingRates) as $column) {
                        unset($data[$column]);
                    }

                    $offer = $this->updateOffer->execute($existing, $data, fromCatalogSync: true);
                    $this->syncCreatives->execute($offer, $creatives);

                    return ['status' => 'locked', 'changed' => $this->changedFields($before, $offer), 'offer' => $offer];
                }
            }

            $offer = $this->updateOffer->execute($existing, $data, fromCatalogSync: true);
            $this->syncCreatives->execute($offer, $creatives);
            $changed = $this->changedFields($before, $offer);

            if ($restoreStatus !== null) {
                $changed[] = 'availability';
            }

            return ['status' => 'updated', 'changed' => $changed, 'offer' => $offer];
        }

        $data['payout_operator'] = $source === 'local' ? PayoutOperator::AffiliateLedger : PayoutOperator::HostManual;
        $offer = $this->createOffer->execute($site, $data);
        $this->syncCreatives->execute($offer, $creatives);

        return ['status' => 'created', 'changed' => [], 'offer' => $offer];
    }

    /**
     * @return list<string>
     */
    private function changedFields(AffiliateOffer $before, AffiliateOffer $after): array
    {
        $fields = [
            'name',
            'rate_base_bp',
            'rate_fixed_minor',
            'currency',
            'cookie_days',
            'volume_tiers',
            'active_promotions',
            'landing_url',
            'source_url',
            'status',
        ];
        $changed = [];

        foreach ($fields as $field) {
            $left = $before->getAttribute($field);
            $right = $after->getAttribute($field);

            if (is_array($left) || is_array($right)) {
                if (CanonicalJson::normalize((array) $left) !== CanonicalJson::normalize((array) $right)) {
                    $changed[] = $field;
                }

                continue;
            }

            if ($left instanceof BackedEnum) {
                $left = $left->value;
            }

            if ($right instanceof BackedEnum) {
                $right = $right->value;
            }

            if ((string) ($left ?? '') !== (string) ($right ?? '')) {
                $changed[] = $field;
            }
        }

        return $changed;
    }

    private function resolveField(mixed $subjectValue, mixed $snapshotValue): mixed
    {
        return $subjectValue ?? $snapshotValue;
    }

    private function absoluteHttpUrl(mixed $url): ?string
    {
        return AbsoluteHttpUrl::normalize(is_string($url) ? $url : null);
    }

    /**
     * @param  array<string, mixed>  $incomingRates
     */
    private static function ratesDiffer(AffiliateOffer $existing, array $incomingRates): bool
    {
        foreach ($incomingRates as $column => $incoming) {
            $current = $existing->getAttribute($column);

            if (is_array($incoming) || is_array($current)) {
                if (CanonicalJson::normalize((array) $current) !== CanonicalJson::normalize((array) $incoming)) {
                    return true;
                }

                continue;
            }

            if ((string) ($current ?? '') !== (string) ($incoming ?? '')) {
                return true;
            }
        }

        return false;
    }
}
