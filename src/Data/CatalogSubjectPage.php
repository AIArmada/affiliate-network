<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Data;

final readonly class CatalogSubjectPage
{
    /**
     * @param  array<string, mixed>  $snapshot
     */
    public function __construct(
        public array $snapshot,
        public ?string $nextCursor = null,
        public bool $truncated = false,
    ) {}

    public function hasMore(): bool
    {
        return $this->nextCursor !== null || $this->truncated;
    }
}
