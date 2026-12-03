<?php

declare(strict_types=1);

namespace App\Admin\Application;

use App\Agent\Domain\Model\Agent;
use App\Field\Domain\Enum\FieldCommunity;
use App\FieldHolder\Community\Domain\Model\Community;

final readonly class CommunityFieldsOverview
{
    public function __construct(
        private CommunityLabeler $communityLabeler,
    ) {
    }

    /**
     * @return list<FieldOverview>
     */
    public function build(Community $community, Agent $adminAgent): array
    {
        // Labels of the related communities, loaded at once
        $labels = $this->communityLabeler->labels(FieldOverview::relatedIds($community, [FieldCommunity::PARENT_COMMUNITY_ID, FieldCommunity::REPLACES]));

        return array_map(
            static fn (FieldCommunity $name): FieldOverview => FieldOverview::of(
                $community,
                $name,
                AdminCommunityFields::label($name),
                AdminCommunityFields::isEditable($name),
                $adminAgent,
                $labels,
            ),
            AdminCommunityFields::displayed(),
        );
    }
}
