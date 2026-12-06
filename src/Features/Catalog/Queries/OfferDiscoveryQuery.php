<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Catalog\Queries;

use AIArmada\AffiliateNetwork\Data\OfferDiscoveryFilter;
use AIArmada\AffiliateNetwork\Data\OfferStatus;
use AIArmada\AffiliateNetwork\Data\OfferVisibility;
use AIArmada\AffiliateNetwork\Data\RestrictionContext;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferDiscoveryPage;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOfferCategory;
use AIArmada\CommerceSupport\Support\LikeSearch;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;

final class OfferDiscoveryQuery
{
    public function __construct(
        private readonly EvaluateOfferRestrictions $restrictions,
        private readonly OfferMetricsQuery $metrics,
    ) {}

    public function execute(OfferDiscoveryFilter $filter): OfferDiscoveryPage
    {
        if ($filter->perPage < 1 || $filter->perPage > 100 || ! in_array($filter->sort, ['featured', 'newest', 'highest_rate', 'epc', 'conversion_rate'], true)) {
            throw new InvalidArgumentException('Invalid discovery page size or sort.');
        }

        $cursor = $this->decodeCursor($filter);
        $now = CarbonImmutable::now();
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

        $context = new RestrictionContext(
            country: $filter->country,
            channel: $filter->channel,
            device: $filter->device,
        );

        if (in_array($filter->sort, ['epc', 'conversion_rate'], true)) {
            return $this->metricPage($query, $filter, $context, $cursor, $now->subDays(30));
        }

        if ($filter->sort === 'highest_rate') {
            $query->orderByDesc('rate_base_bp');
        } elseif ($filter->sort === 'newest') {
            $query->orderByDesc('published_at');
        } else {
            $query->orderByDesc('is_featured')->orderByDesc('published_at');
        }

        $offers = [];
        $afterCursor = $cursor === null;

        foreach ($query->orderBy('id')->lazy(200) as $model) {
            $offer = $model->toRecord();

            if (! $afterCursor) {
                $afterCursor = $offer->id === $cursor['id'];

                continue;
            }

            if ($this->restrictions->evaluate($offer, $context) !== null) {
                continue;
            }

            $offers[] = $offer;

            if (count($offers) > $filter->perPage) {
                break;
            }
        }

        if (! $afterCursor) {
            throw new InvalidArgumentException('The discovery cursor no longer matches an offer.');
        }

        $hasMore = count($offers) > $filter->perPage;
        $offers = array_slice($offers, 0, $filter->perPage);

        return new OfferDiscoveryPage(
            offers: $offers,
            nextCursor: $hasMore ? $this->encodeCursor($filter, $offers[count($offers) - 1]->id, null) : null,
        );
    }

    /**
     * @param  Builder<AffiliateOffer>  $query
     * @param  array{id: string, score: float|null}|null  $cursor
     */
    private function metricPage(Builder $query, OfferDiscoveryFilter $filter, RestrictionContext $context, ?array $cursor, CarbonImmutable $since): OfferDiscoveryPage
    {
        $ranked = [];

        foreach ($query->lazyById(200)->chunk(200) as $batch) {
            $eligible = [];

            foreach ($batch as $model) {
                $offer = $model->toRecord();

                if ($this->restrictions->evaluate($offer, $context) === null) {
                    $eligible[] = $offer;
                }
            }

            $scores = $this->metrics->rankingScores($eligible, $filter->sort, $since);

            foreach ($eligible as $offer) {
                $score = $scores[$offer->id];

                if ($cursor !== null && ($score > $cursor['score'] || ($score === $cursor['score'] && strcmp($offer->id, $cursor['id']) <= 0))) {
                    continue;
                }

                $ranked[] = ['offer' => $offer, 'score' => $score];
            }

            usort($ranked, static fn (array $a, array $b): int => ($b['score'] <=> $a['score']) ?: strcmp($a['offer']->id, $b['offer']->id));
            $ranked = array_slice($ranked, 0, $filter->perPage + 1);
        }

        $hasMore = count($ranked) > $filter->perPage;
        $ranked = array_slice($ranked, 0, $filter->perPage);
        $last = $ranked[count($ranked) - 1] ?? null;

        return new OfferDiscoveryPage(
            offers: array_column($ranked, 'offer'),
            nextCursor: $hasMore && $last !== null ? $this->encodeCursor($filter, $last['offer']->id, $last['score']) : null,
        );
    }

    private function encodeCursor(OfferDiscoveryFilter $filter, string $id, ?float $score): string
    {
        return base64_encode(json_encode(['sort' => $filter->sort, 'id' => $id, 'score' => $score], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** @return array{id: string, score: float|null}|null */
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

        $metric = in_array($filter->sort, ['epc', 'conversion_rate'], true);

        if (! is_array($cursor)
            || ($cursor['sort'] ?? null) !== $filter->sort
            || ! is_string($cursor['id'] ?? null)
            || ! Str::isUuid($cursor['id'])
            || ! array_key_exists('score', $cursor)
            || ($metric && (! is_float($cursor['score']) && ! is_int($cursor['score'])))
            || (! $metric && $cursor['score'] !== null)) {
            throw new InvalidArgumentException('Invalid discovery cursor.');
        }

        $score = $metric ? (float) $cursor['score'] : null;

        if ($score !== null && ! is_finite($score)) {
            throw new InvalidArgumentException('Invalid discovery cursor.');
        }

        return ['id' => mb_strtolower($cursor['id']), 'score' => $score];
    }

    /**
     * @return list<string>
     */
    private function descendantCategoryIds(string $categoryId): array
    {
        $ids = [$categoryId];
        $frontier = [$categoryId];

        while (count($frontier) > 0) {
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
