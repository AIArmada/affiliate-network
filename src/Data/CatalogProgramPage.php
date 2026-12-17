<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Data;

use InvalidArgumentException;

final readonly class CatalogProgramPage
{
    /** @var list<string> */
    public array $programIds;

    /**
     * @param  array<array-key, mixed>  $programIds
     */
    public function __construct(
        array $programIds,
        public ?string $nextCursor = null,
        public bool $truncated = false,
        public ?string $revision = null,
        public ?int $total = null,
        public bool $complete = false,
    ) {
        if (! array_is_list($programIds)) {
            throw new InvalidArgumentException('Invalid catalog program list.');
        }

        $ids = [];

        foreach ($programIds as $programId) {
            if (! is_string($programId) || $programId === '' || $programId !== mb_trim($programId)) {
                throw new InvalidArgumentException('Invalid catalog program identity.');
            }

            $ids[] = $programId;
        }

        $this->programIds = $ids;
    }

    public function hasMore(): bool
    {
        return $this->nextCursor !== null || $this->truncated;
    }
}
