<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers;

use AIArmada\AffiliateNetwork\Contracts\CatalogReader;
use AIArmada\AffiliateNetwork\Data\CatalogProgramPage;
use AIArmada\AffiliateNetwork\Data\CatalogSubjectPage;
use AIArmada\AffiliateNetwork\Data\SiteCatalogEndpoint;
use AIArmada\AffiliateNetwork\Exceptions\OfferNotFoundException;
use AIArmada\AffiliateNetwork\Platform\BoundedHttpResponseBody;
use AIArmada\CommerceSupport\Drivers\Http\PinnedHttpClient;
use AIArmada\CommerceSupport\Support\PublicHttpUrlGuard;
use AIArmada\CommerceSupport\Support\ValidatedHttpTarget;
use Illuminate\Http\Client\Response;
use JsonException;
use Throwable;

final class RemoteCatalogHttpDriver implements CatalogReader
{
    public function __construct(
        private readonly PublicHttpUrlGuard $urlGuard = new PublicHttpUrlGuard,
        private readonly PinnedHttpClient $http = new PinnedHttpClient,
    ) {}

    public function snapshotPage(SiteCatalogEndpoint $site, string $programId, ?string $cursor = null, int $limit = 100): CatalogSubjectPage
    {
        if ($site->catalogUrl === null || $site->catalogUrl === '') {
            throw new OfferNotFoundException('Site has no catalog_url for remote read.');
        }

        $base = mb_rtrim($site->catalogUrl, '/');
        $query = http_build_query(array_filter([
            'limit' => max(1, $limit),
            'cursor' => $cursor,
        ], static fn (mixed $value): bool => $value !== null && $value !== ''));

        $target = $this->urlGuard->validate("{$base}/programs/" . rawurlencode($programId) . '/catalog' . ($query !== '' ? '?' . $query : ''));
        $data = $this->get($target, $this->token($site), 'Catalog');

        if (($data['version'] ?? null) !== 'v2'
            || ($data['program_id'] ?? null) !== $programId
            || ! is_array($data['subjects'] ?? null)
            || ! array_is_list($data['subjects'])
            || ! is_array($data['creatives'] ?? null)
            || ! array_is_list($data['creatives'])) {
            throw new OfferNotFoundException('Invalid catalog payload.');
        }

        return new CatalogSubjectPage($data, $this->nextCursor($data, 'Catalog'), $this->truncated($data));
    }

    public function programIdsPage(SiteCatalogEndpoint $site, ?string $cursor = null, int $limit = 100): CatalogProgramPage
    {
        if ($site->catalogUrl === null || $site->catalogUrl === '') {
            throw new OfferNotFoundException('Site has no catalog_url for remote read.');
        }

        $base = mb_rtrim($site->catalogUrl, '/');
        $query = http_build_query(array_filter([
            'limit' => max(1, $limit),
            'cursor' => $cursor,
        ], static fn (mixed $value): bool => $value !== null && $value !== ''));

        $target = $this->urlGuard->validate("{$base}/programs" . ($query !== '' ? '?' . $query : ''));
        $data = $this->get($target, $this->token($site), 'Program list');

        if (! isset($data['data']) || ! is_array($data['data']) || ! array_is_list($data['data'])) {
            throw new OfferNotFoundException('Invalid program list payload.');
        }

        $ids = [];

        foreach ($data['data'] as $row) {
            if (! is_array($row) || ! is_string($row['program_id'] ?? null) || $row['program_id'] === '' || $row['program_id'] !== mb_trim($row['program_id'])) {
                throw new OfferNotFoundException('Invalid program list row.');
            }

            $id = $row['program_id'];

            if (in_array($id, $ids, true)) {
                throw new OfferNotFoundException('Duplicate program identity in program list.');
            }

            $ids[] = $id;
        }

        $next = $this->nextCursor($data, 'Program list');
        $truncated = $this->truncated($data);

        return new CatalogProgramPage(
            $ids,
            $next,
            $truncated,
            is_string($data['revision'] ?? null) ? $data['revision'] : null,
            is_int($data['total'] ?? null) ? $data['total'] : null,
            $next === null && ! $truncated && ($data['complete'] ?? false) === true,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function nextCursor(array $data, string $label): ?string
    {
        foreach (['complete', 'subjects_complete', 'has_more', 'truncated', 'incomplete'] as $flag) {
            if (array_key_exists($flag, $data) && ! is_bool($data[$flag])) {
                throw new OfferNotFoundException('Invalid catalog completeness flag.');
            }
        }

        foreach (['total', 'subjects_total'] as $key) {
            if (array_key_exists($key, $data) && (! is_int($data[$key]) || $data[$key] < 0)) {
                throw new OfferNotFoundException('Invalid catalog total.');
            }
        }

        foreach (['revision', 'catalog_revision'] as $key) {
            if (array_key_exists($key, $data) && (! is_string($data[$key]) || mb_trim($data[$key]) === '')) {
                throw new OfferNotFoundException('Invalid catalog revision.');
            }
        }

        if (isset($data['revision'], $data['catalog_revision']) && $data['revision'] !== $data['catalog_revision']) {
            throw new OfferNotFoundException('Conflicting catalog revision evidence.');
        }

        if ((($data['complete'] ?? false) === true || ($data['subjects_complete'] ?? false) === true)
            && (($data['truncated'] ?? false) === true || ($data['incomplete'] ?? false) === true
                || ($data['complete'] ?? true) === false || ($data['subjects_complete'] ?? true) === false)) {
            throw new OfferNotFoundException('Conflicting catalog completeness evidence.');
        }

        $cursor = $data['next_cursor'] ?? null;

        if ($cursor !== null && (! is_string($cursor) || $cursor === '')) {
            throw new OfferNotFoundException('Invalid catalog continuation cursor.');
        }

        if (is_string($cursor)) {
            if (($data['complete'] ?? false) === true || ($data['subjects_complete'] ?? false) === true || ($data['has_more'] ?? true) === false) {
                throw new OfferNotFoundException('Catalog continuation contradicts completeness evidence.');
            }

            return $cursor;
        }

        if (($data['has_more'] ?? false) === true) {
            throw new OfferNotFoundException(sprintf('%s payload indicates more records without a continuation cursor.', $label));
        }

        return null;
    }

    /** @param array<string, mixed> $data */
    private function truncated(array $data): bool
    {
        if (($data['truncated'] ?? false) === true || ($data['incomplete'] ?? false) === true
            || (($data['next_cursor'] ?? null) === null && (($data['complete'] ?? true) === false || ($data['subjects_complete'] ?? true) === false))) {
            return true;
        }

        return ($data['next_cursor'] ?? null) === null
            && ($data['complete'] ?? false) !== true
            && ($data['subjects_complete'] ?? false) !== true;
    }

    private function token(SiteCatalogEndpoint $site): ?string
    {
        if ($site->catalogTokenEncrypted === null || $site->catalogTokenEncrypted === '') {
            return null;
        }

        try {
            $token = decrypt($site->catalogTokenEncrypted);
        } catch (Throwable) {
            throw new OfferNotFoundException('Catalog token cannot be decrypted.');
        }

        return is_string($token) ? $token : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function get(ValidatedHttpTarget $target, ?string $token, string $label): array
    {
        try {
            $response = $this->http->send(
                method: 'GET',
                target: $target,
                headers: array_filter([
                    'Accept' => 'application/json',
                    'Authorization' => $token !== null && $token !== '' ? 'Bearer ' . $token : null,
                ]),
                connectTimeout: max(1, (int) config('affiliate-network.http.connect_timeout_seconds', 3)),
                timeout: max(1, (int) config('affiliate-network.http.timeout_seconds', 5)),
                attempts: max(1, (int) config('affiliate-network.http.retries', 1)),
                retrySleepMilliseconds: max(0, (int) config('affiliate-network.http.retry_sleep_ms', 150)),
            );
        } catch (Throwable $exception) {
            throw new OfferNotFoundException(sprintf('%s fetch failed: %s', $label, $exception->getMessage()));
        }

        if (! $response->successful()) {
            throw new OfferNotFoundException(sprintf('%s fetch failed with status %d.', $label, $response->status()));
        }

        return $this->decodePayload($response, $label);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodePayload(Response $response, string $label): array
    {
        $body = BoundedHttpResponseBody::read(
            $response,
            (int) config('affiliate-network.http.max_response_bytes', 1024 * 1024),
        );

        if ($body === null) {
            throw new OfferNotFoundException(sprintf('%s response exceeded the configured size limit.', $label));
        }

        try {
            $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new OfferNotFoundException(sprintf('Invalid %s payload.', mb_strtolower($label)));
        }

        if (! is_array($data)) {
            throw new OfferNotFoundException(sprintf('Invalid %s payload.', mb_strtolower($label)));
        }

        return $data;
    }
}
