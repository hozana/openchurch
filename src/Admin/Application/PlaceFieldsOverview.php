<?php

declare(strict_types=1);

namespace App\Admin\Application;

use App\Agent\Domain\Model\Agent;
use App\Field\Domain\Enum\FieldPlace;
use App\FieldHolder\Place\Domain\Model\Place;

final readonly class PlaceFieldsOverview
{
    public function __construct(
        private CommunityLabeler $communityLabeler,
        private PlaceLabeler $placeLabeler,
    ) {
    }

    /**
     * @return list<FieldOverview>
     */
    public function build(Place $place, Agent $adminAgent): array
    {
        // Labels of the related parishes and places, loaded at once
        $labels = $this->communityLabeler->labels(FieldOverview::relatedIds($place, [FieldPlace::PARENT_COMMUNITIES]), withParent: true)
            + $this->placeLabeler->labels(FieldOverview::relatedIds($place, [FieldPlace::REPLACES]));

        return array_map(
            static fn (FieldPlace $name): FieldOverview => FieldOverview::of(
                $place,
                $name,
                AdminPlaceFields::label($name),
                AdminPlaceFields::isEditable($name),
                $adminAgent,
                $labels,
            ),
            AdminPlaceFields::displayed(),
        );
    }
}
