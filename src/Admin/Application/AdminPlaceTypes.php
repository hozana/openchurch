<?php

declare(strict_types=1);

namespace App\Admin\Application;

use App\FieldHolder\Place\Domain\Enum\PlaceType;

/**
 * The labels of the place types in the admin backend.
 */
final class AdminPlaceTypes
{
    public static function label(PlaceType $type): string
    {
        return match ($type) {
            PlaceType::CHURCH => 'Église',
            PlaceType::CATHEDRAL => 'Cathédrale',
            PlaceType::CHAPEL => 'Chapelle',
            PlaceType::PARISH_HALL => 'Salle paroissiale',
            PlaceType::ABBEY => 'Abbaye',
            PlaceType::CRYPT => 'Crypte',
        };
    }
}
