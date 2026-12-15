<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Attribution\Actions;

use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use AIArmada\Links\Actions\ReadHumanClickCount;
use AIArmada\Links\Models\Link;
use Illuminate\Support\Str;
use LogicException;

final readonly class SynchronizeLinkClicks
{
    public function __construct(private ReadHumanClickCount $counts) {}

    public function execute(string $publicLinkId, string $subjectType, string $subjectId, string $clickId): void
    {
        if (! Str::isUuid($publicLinkId) || ! Str::isUuid($subjectId)) {
            return;
        }

        $model = new AffiliateOfferLink;

        if ($model->getConnection() !== (new Link)->getConnection()) {
            throw new LogicException('Network click projection requires a shared Links connection.');
        }

        $query = AffiliateOfferLink::query()->withoutGlobalScopes()->where('link_id', $publicLinkId);

        if ($subjectType === $model->getMorphClass()) {
            $query->whereKey($subjectId)->whereNull('canonical_tracking_link_id');
        } else {
            $query->where('canonical_tracking_link_id', $subjectId);
        }

        $count = $this->counts->handle($publicLinkId, $subjectType, $subjectId, $clickId);

        if ($count !== null) {
            $query->where('clicks', '<', $count)->update(['clicks' => $count]);
        }
    }
}
