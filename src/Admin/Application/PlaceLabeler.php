<?php

declare(strict_types=1);

namespace App\Admin\Application;

use App\Field\Domain\Enum\FieldPlace;
use App\FieldHolder\Place\Domain\Model\Place;
use App\FieldHolder\Place\Domain\Repository\PlaceRepositoryInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The names under which the admin backend displays places.
 */
final readonly class PlaceLabeler
{
    public function __construct(
        private PlaceRepositoryInterface $placeRepo,
    ) {
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, string> labels indexed by place id
     */
    public function labels(array $ids): array
    {
        $uuids = array_values(array_map(Uuid::fromString(...), array_filter($ids, Uuid::isValid(...))));
        if ([] === $uuids) {
            // An empty list of ids would select every place
            return [];
        }

        $labels = [];
        foreach ($this->placeRepo->addSelectField()->ofIds($uuids)->asCollection() as $place) {
            if ($place->id instanceof Uuid) {
                $labels[$place->id->toString()] = self::label($place);
            }
        }

        return $labels;
    }

    public static function name(Place $place): ?string
    {
        $name = $place->getMostTrustableFieldByName(FieldPlace::NAME)?->getValue();

        return is_string($name) ? $name : null;
    }

    public static function label(Place $place): string
    {
        return self::name($place) ?? $place->id?->toString() ?? '';
    }

    /**
     * The label of the retained type, if it is a known one.
     */
    public static function typeLabel(Place $place): ?string
    {
        $type = $place->getMostTrustableFieldByName(FieldPlace::TYPE)?->getValue();

        return is_string($type) ? AdminPlaceFields::choiceLabels(FieldPlace::TYPE)[$type] ?? null : null;
    }
}
