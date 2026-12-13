<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Enrollment\Api;

interface ApplicationSignalReader
{
    /** @return array{offer_id: string, affiliate_id: string, status: string, updated_at: string, approved_at: string|null}|null */
    public function findSignalApplication(string $id): ?array;
}
