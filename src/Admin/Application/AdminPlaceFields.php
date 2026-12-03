<?php

declare(strict_types=1);

namespace App\Admin\Application;

use App\Field\Domain\Enum\FieldPlace;
use App\FieldHolder\Place\Domain\Enum\PlaceDeletionReason;
use App\FieldHolder\Place\Domain\Enum\PlaceState;
use App\FieldHolder\Place\Domain\Enum\PlaceType;

/**
 * Which place fields the admin backend displays, and which ones it lets admins edit.
 */
final class AdminPlaceFields
{
    /**
     * The identifiers come from the synchro. The state and the deletion reason change along with each other, through
     * the deletion of the place. No admin screen picks the places a place replaces.
     */
    private const array READ_ONLY = [
        FieldPlace::MESSESINFO_ID,
        FieldPlace::WIKIDATA_ID,
        FieldPlace::WIKIDATA_UPDATED_AT,
        FieldPlace::STATE,
        FieldPlace::DELETION_REASON,
        FieldPlace::REPLACES,
    ];

    /** An alias of parentCommunities, which the synchro writes with Wikidata ids */
    private const array HIDDEN = [
        FieldPlace::PARENT_WIKIDATA_IDS,
    ];

    /** The coordinates of the position: one without the other would locate the place wrongly */
    public const array POSITION = [FieldPlace::LATITUDE, FieldPlace::LONGITUDE];

    /**
     * @return list<FieldPlace>
     */
    public static function displayed(): array
    {
        return array_values(array_filter(
            FieldPlace::cases(),
            static fn (FieldPlace $field): bool => !in_array($field, self::HIDDEN, true),
        ));
    }

    /**
     * @return list<FieldPlace>
     */
    public static function editable(): array
    {
        return array_values(array_filter(
            self::displayed(),
            static fn (FieldPlace $field): bool => !in_array($field, self::READ_ONLY, true),
        ));
    }

    public static function isEditable(FieldPlace $field): bool
    {
        return in_array($field, self::editable(), true);
    }

    /**
     * The fields whose admin values are reset along with the one of this field.
     *
     * @return list<FieldPlace>
     */
    public static function resetTogether(FieldPlace $field): array
    {
        return in_array($field, self::POSITION, true) ? self::POSITION : [$field];
    }

    public static function label(FieldPlace $field): string
    {
        return match ($field) {
            FieldPlace::NAME => 'Nom',
            FieldPlace::TYPE => 'Type',
            FieldPlace::IS_PARISH_CHURCH => 'Église paroissiale',
            FieldPlace::WEBSITE => 'Site web',
            FieldPlace::CAPACITY => 'Capacité',
            FieldPlace::ADDRESS => 'Adresse',
            FieldPlace::ZIPCODE => 'Code postal',
            FieldPlace::CITY => 'Ville',
            FieldPlace::COUNTRY_CODE => 'Code pays',
            FieldPlace::LATITUDE => 'Latitude',
            FieldPlace::LONGITUDE => 'Longitude',
            FieldPlace::MESSESINFO_ID => 'Identifiant Messes.info',
            FieldPlace::WIKIDATA_ID => 'Identifiant Wikidata',
            FieldPlace::STATE => 'État',
            FieldPlace::DELETION_REASON => 'Motif de suppression',
            FieldPlace::REPLACES => 'Remplace',
            FieldPlace::PARENT_COMMUNITIES => 'Paroisses',
            FieldPlace::PARENT_WIKIDATA_IDS => 'Identifiants Wikidata des paroisses',
            FieldPlace::WIKIDATA_UPDATED_AT => 'Mise à jour Wikidata',
        };
    }

    /**
     * The labels of the values of the fields which hold one of a list.
     *
     * @return array<string, string>
     */
    public static function choiceLabels(FieldPlace $field): array
    {
        $cases = match ($field) {
            FieldPlace::TYPE => PlaceType::cases(),
            FieldPlace::STATE => PlaceState::cases(),
            FieldPlace::DELETION_REASON => PlaceDeletionReason::cases(),
            default => [],
        };

        $labels = [];
        foreach ($cases as $case) {
            $labels[$case->value] = match ($case) {
                PlaceType::CHURCH => 'Église',
                PlaceType::CATHEDRAL => 'Cathédrale',
                PlaceType::CHAPEL => 'Chapelle',
                PlaceType::PARISH_HALL => 'Salle paroissiale',
                PlaceType::ABBEY => 'Abbaye',
                PlaceType::CRYPT => 'Crypte',
                PlaceState::ACTIVE => 'Actif',
                PlaceState::DELETED => 'Supprimé',
                PlaceDeletionReason::GARBAGE => 'Donnée erronée',
                PlaceDeletionReason::DUPLICATE => 'Doublon',
                PlaceDeletionReason::DESTROYED => 'Détruit',
                PlaceDeletionReason::DESECRATED => 'Désacralisé',
            };
        }

        return $labels;
    }
}
