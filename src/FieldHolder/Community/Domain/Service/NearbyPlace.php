<?php

declare(strict_types=1);

namespace App\FieldHolder\Community\Domain\Service;

/**
 * A document of the places index found by proximity: a place has one per parish it belongs to.
 */
final readonly class NearbyPlace
{
    public function __construct(
        public string $placeId,
        /** null for a place belonging to no parish */
        public ?string $parishId,
        /** In km */
        public float $distance,
    ) {
    }
}
