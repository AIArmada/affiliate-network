<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Catalog\Queries;

use AIArmada\AffiliateNetwork\Data\OfferDiscoveryFilter;
use AIArmada\AffiliateNetwork\Data\OfferStatus;
use AIArmada\AffiliateNetwork\Data\OfferVisibility;
use AIArmada\AffiliateNetwork\Data\RestrictionContext;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferDiscoveryPage;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferRecord;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOfferCategory;
use AIArmada\CommerceSupport\Support\IdentifierExpression;
use AIArmada\CommerceSupport\Support\LikeSearch;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;

final class OfferDiscoveryQuery
{
    public function __construct(
        private readonly OfferMetricsQuery $metrics,
    ) {}

    public function execute(OfferDiscoveryFilter $filter): OfferDiscoveryPage
    {
        if ($filter->perPage < 1 || $filter->perPage > 100 || ! in_array($filter->sort, ['featured', 'newest', 'highest_rate', 'epc', 'conversion_rate'], true)) {
            throw new InvalidArgumentException('Invalid discovery page size or sort.');
        }

        $cursor = $this->decodeCursor($filter);
        $now = CarbonImmutable::now();
        $context = new RestrictionContext(
            country: $filter->country,
            channel: $filter->channel,
            device: $filter->device,
        );
        $query = $this->eligibleQuery($filter, $context, $now);

        if (in_array($filter->sort, ['epc', 'conversion_rate'], true)) {
            return $this->metricPage($query, $filter, $cursor, $now->subDays(30));
        }

        $this->applySort($query, $filter->sort);

        if ($cursor !== null) {
            $this->applyKeyset($query, $filter->sort, $cursor);
        }

        $offers = $query
            ->limit($filter->perPage + 1)
            ->get()
            ->map(static fn (AffiliateOffer $model): OfferRecord => $model->toRecord())
            ->all();

        $hasMore = count($offers) > $filter->perPage;
        $offers = array_slice($offers, 0, $filter->perPage);
        $last = $offers[count($offers) - 1] ?? null;

        return new OfferDiscoveryPage(
            offers: $offers,
            nextCursor: $hasMore && $last !== null
                ? $this->encodeCursor($filter, $last->id, $this->sortValueForOffer($last, $filter->sort))
                : null,
        );
    }

    /** @return Builder<AffiliateOffer> */
    private function eligibleQuery(OfferDiscoveryFilter $filter, RestrictionContext $context, CarbonImmutable $now): Builder
    {
        $query = AffiliateOffer::query()
            ->withoutGlobalScopes()
            ->where('status', OfferStatus::Published)
            ->where('visibility', OfferVisibility::Public)
            ->whereSiteVerified()
            ->where('published_at', '<=', $now)
            ->where(fn (Builder $builder) => $builder->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn (Builder $builder) => $builder->whereNull('ends_at')->orWhere('ends_at', '>=', $now))
            ->where(fn (Builder $builder) => $builder->whereNull('archived_at')->orWhere('archived_at', '>=', $now));

        if ($filter->categoryId !== null && $filter->categoryId !== '') {
            $query->whereIn('category_id', $this->descendantCategoryIds($filter->categoryId));
        }

        if ($filter->search !== null && mb_trim($filter->search) !== '') {
            $term = LikeSearch::contains(mb_trim($filter->search));
            $query->where(function (Builder $builder) use ($term): void {
                LikeSearch::whereLike($builder, 'name', $term);
                LikeSearch::orWhereLike($builder, 'description', $term);
            });
        }

        if ($filter->currency !== null && $filter->currency !== '') {
            $query->where('currency', mb_strtoupper($filter->currency));
        }

        if ($filter->minRateBp !== null) {
            $query->where(function (Builder $builder) use ($filter): void {
                $builder->where('rate_base_bp', '>=', (int) $filter->minRateBp)
                    ->orWhereNotNull('rate_fixed_minor');
            });
        }

        if ($filter->requiresApproval !== null) {
            $query->where('requires_approval', $filter->requiresApproval);
        }

        if ($filter->featured !== null) {
            $query->where('is_featured', $filter->featured);
        }

        $this->applyRestrictionFilters($query, $context);

        return $query;
    }

    /** @param Builder<AffiliateOffer> $query */
    private function applyRestrictionFilters(Builder $query, RestrictionContext $context): void
    {
        $restrictions = $query->getModel()->qualifyColumn('restrictions');
        $dimensions = [
            [$context->country, 'allowed_countries', 'blocked_countries', true],
            [$context->channel, 'allowed_channels', 'blocked_channels', false],
            [$context->device, 'allowed_devices', 'blocked_devices', false],
        ];

        foreach ($dimensions as [$value, $allowedKey, $blockedKey, $failClosed]) {
            $allowed = $this->restrictionArrayExpression($restrictions, $allowedKey);
            $blocked = $this->restrictionArrayExpression($restrictions, $blockedKey);

            if ($value !== null) {
                $needle = mb_strtolower(mb_trim($value));
                $query->whereRaw(
                    new IdentifierExpression(
                        'NOT EXISTS (SELECT 1 FROM jsonb_array_elements_text(%s) AS restriction_item WHERE lower(btrim(restriction_item)) = ?)',
                        [$blocked],
                    ),
                    [$needle],
                );
                $query->whereRaw(
                    new IdentifierExpression(
                        '(jsonb_array_length(%s) = 0 OR EXISTS (SELECT 1 FROM jsonb_array_elements_text(%s) AS restriction_item WHERE lower(btrim(restriction_item)) = ?))',
                        [$allowed, $allowed],
                    ),
                    [$needle],
                );
            } elseif ($failClosed) {
                $query->whereRaw(
                    new IdentifierExpression('jsonb_array_length(%s) = 0', [$allowed]),
                );
            }
        }
    }

    private function restrictionArrayExpression(string $column, string $key): IdentifierExpression
    {
        $template = match ($key) {
            'allowed_countries' => "CASE WHEN jsonb_typeof(%s->'allowed_countries') = 'array' THEN %s->'allowed_countries' ELSE '[]'::jsonb END",
            'blocked_countries' => "CASE WHEN jsonb_typeof(%s->'blocked_countries') = 'array' THEN %s->'blocked_countries' ELSE '[]'::jsonb END",
            'allowed_channels' => "CASE WHEN jsonb_typeof(%s->'allowed_channels') = 'array' THEN %s->'allowed_channels' ELSE '[]'::jsonb END",
            'blocked_channels' => "CASE WHEN jsonb_typeof(%s->'blocked_channels') = 'array' THEN %s->'blocked_channels' ELSE '[]'::jsonb END",
            'allowed_devices' => "CASE WHEN jsonb_typeof(%s->'allowed_devices') = 'array' THEN %s->'allowed_devices' ELSE '[]'::jsonb END",
            default => "CASE WHEN jsonb_typeof(%s->'blocked_devices') = 'array' THEN %s->'blocked_devices' ELSE '[]'::jsonb END",
        };

        return new IdentifierExpression($template, [$column, $column]);
    }

    /** @param Builder<AffiliateOffer> $query */
    private function applySort(Builder $query, string $sort): void
    {
        if ($sort === 'highest_rate') {
            $query->orderByDesc('rate_base_bp')->orderBy('id');
        } elseif ($sort === 'newest') {
            $query->orderByDesc('published_at')->orderBy('id');
        } else {
            $query->orderByDesc('is_featured')->orderByDesc('published_at')->orderBy('id');
        }
    }

    /**
     * @param  Builder<AffiliateOffer>  $query
     * @param  array{id: string, score: float|null, sort_value: mixed}  $cursor
     */
    private function applyKeyset(Builder $query, string $sort, array $cursor): void
    {
        $id = $cursor['id'];

        if ($sort === 'highest_rate') {
            if ($cursor['sort_value'] === null) {
                $query->where(function (Builder $builder) use ($id): void {
                    $builder->where(function (Builder $nullRate) use ($id): void {
                        $nullRate->whereNull('rate_base_bp')->where('id', '>', $id);
                    })->orWhereNotNull('rate_base_bp');
                });

                return;
            }

            $rate = $cursor['sort_value'];

            if (! is_int($rate)) {
                throw new InvalidArgumentException('Invalid discovery cursor.');
            }

            $query->where(function (Builder $builder) use ($rate, $id): void {
                $builder->where('rate_base_bp', '<', $rate)
                    ->orWhere(function (Builder $tie) use ($rate, $id): void {
                        $tie->where('rate_base_bp', '=', $rate)->where('id', '>', $id);
                    });
            });

            return;
        }

        if ($sort === 'newest') {
            $published = $cursor['sort_value'];

            if (! is_string($published)) {
                throw new InvalidArgumentException('Invalid discovery cursor.');
            }

            $query->where(function (Builder $builder) use ($published, $id): void {
                $builder->where('published_at', '<', $published)
                    ->orWhere(function (Builder $tie) use ($published, $id): void {
                        $tie->where('published_at', '=', $published)->where('id', '>', $id);
                    });
            });

            return;
        }

        $value = $cursor['sort_value'];

        if (! is_array($value) || ! is_int($value['featured'] ?? null) || ! is_string($value['published'] ?? null)) {
            throw new InvalidArgumentException('Invalid discovery cursor.');
        }

        $featured = $value['featured'];
        $published = $value['published'];

        $query->where(function (Builder $builder) use ($featured, $published, $id): void {
            $builder->whereRaw('CASE WHEN is_featured THEN 1 ELSE 0 END < ?', [$featured])
                ->orWhere(function (Builder $sameFeatured) use ($featured, $published, $id): void {
                    $sameFeatured->whereRaw('CASE WHEN is_featured THEN 1 ELSE 0 END = ?', [$featured])
                        ->where(function (Builder $afterPublished) use ($published, $id): void {
                            $afterPublished->where('published_at', '<', $published)
                                ->orWhere(function (Builder $tie) use ($published, $id): void {
                                    $tie->where('published_at', '=', $published)->where('id', '>', $id);
                                });
                        });
                });
        });
    }

    /**
     * @param  Builder<AffiliateOffer>  $query
     * @param  array{id: string, score: float|null, sort_value: mixed}|null  $cursor
     */
    private function metricPage(Builder $query, OfferDiscoveryFilter $filter, ?array $cursor, CarbonImmutable $since): OfferDiscoveryPage
    {
        $offers = array_values($query
            ->orderBy('id')
            ->get()
            ->map(static fn (AffiliateOffer $model): OfferRecord => $model->toRecord())
            ->all());
        $scores = $this->metrics->rankingScores($offers, $filter->sort, $since);
        $ranked = [];

        foreach ($offers as $offer) {
            $score = $scores[$offer->id];

            if ($cursor !== null && ($score > $cursor['score'] || ($score === $cursor['score'] && strcmp($offer->id, $cursor['id']) <= 0))) {
                continue;
            }

            $ranked[] = ['offer' => $offer, 'score' => $score];
        }

        usort($ranked, static fn (array $a, array $b): int => ($b['score'] <=> $a['score']) ?: strcmp($a['offer']->id, $b['offer']->id));

        $hasMore = count($ranked) > $filter->perPage;
        $ranked = array_slice($ranked, 0, $filter->perPage);
        $last = $ranked[count($ranked) - 1] ?? null;

        return new OfferDiscoveryPage(
            offers: array_column($ranked, 'offer'),
            nextCursor: $hasMore && $last !== null ? $this->encodeCursor($filter, $last['offer']->id, $last['score']) : null,
        );
    }

    private function sortValueForOffer(OfferRecord $offer, string $sort): mixed
    {
        return match ($sort) {
            'featured' => [
                'featured' => $offer->isFeatured ? 1 : 0,
                'published' => $offer->publishedAt?->toIso8601String() ?? '',
            ],
            'newest' => $offer->publishedAt?->toIso8601String() ?? '',
            'highest_rate' => $offer->rateBaseBp,
            default => null,
        };
    }

    private function encodeCursor(OfferDiscoveryFilter $filter, string $id, mixed $value): string
    {
        $metric = in_array($filter->sort, ['epc', 'conversion_rate'], true);
        $payload = [
            'sort' => $filter->sort,
            'id' => $id,
            'score' => $metric ? (float) $value : null,
            'sort_value' => $metric ? null : $value,
        ];

        return base64_encode(json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** @return array{id: string, score: float|null, sort_value: mixed}|null */
    private function decodeCursor(OfferDiscoveryFilter $filter): ?array
    {
        if ($filter->cursor === null) {
            return null;
        }

        $decoded = base64_decode($filter->cursor, true);

        if ($decoded === false || mb_strlen($decoded, '8bit') > 512) {
            throw new InvalidArgumentException('Invalid discovery cursor.');
        }

        try {
            $cursor = json_decode($decoded, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Invalid discovery cursor.', 0, $exception);
        }

        if (! is_array($cursor) || ($cursor['sort'] ?? null) !== $filter->sort
            || ! is_string($cursor['id'] ?? null) || ! Str::isUuid($cursor['id'])
            || ! array_key_exists('score', $cursor)) {
            throw new InvalidArgumentException('Invalid discovery cursor.');
        }

        if (in_array($filter->sort, ['epc', 'conversion_rate'], true)) {
            if (! is_float($cursor['score']) && ! is_int($cursor['score'])) {
                throw new InvalidArgumentException('Invalid discovery cursor.');
            }

            $score = (float) $cursor['score'];

            if (! is_finite($score)) {
                throw new InvalidArgumentException('Invalid discovery cursor.');
            }

            return ['id' => mb_strtolower($cursor['id']), 'score' => $score, 'sort_value' => null];
        }

        if ($cursor['score'] !== null) {
            throw new InvalidArgumentException('Invalid discovery cursor.');
        }

        $sortValue = $cursor['sort_value'] ?? null;
        $valid = match ($filter->sort) {
            'featured' => is_array($sortValue)
                && is_int($sortValue['featured'] ?? null)
                && in_array($sortValue['featured'], [0, 1], true)
                && is_string($sortValue['published'] ?? null),
            'newest' => is_string($sortValue),
            'highest_rate' => $sortValue === null || is_int($sortValue),
            default => false,
        };

        if (! $valid) {
            throw new InvalidArgumentException('Invalid discovery cursor.');
        }

        return ['id' => mb_strtolower($cursor['id']), 'score' => null, 'sort_value' => $sortValue];
    }

    /**
     * @return list<string>
     */
    private function descendantCategoryIds(string $categoryId): array
    {
        $ids = [$categoryId];
        $frontier = [$categoryId];

        while (true) {
            $children = AffiliateOfferCategory::query()
                ->withoutGlobalScopes()
                ->whereIn('parent_id', $frontier)
                ->pluck('id')
                ->map(static fn (mixed $id): string => (string) $id)
                ->all();

            $new = array_values(array_diff($children, $ids));

            if (count($new) === 0) {
                break;
            }

            $ids = [...$ids, ...$new];
            $frontier = $new;
        }

        return $ids;
    }
}
