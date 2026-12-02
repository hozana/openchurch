<?php

declare(strict_types=1);

namespace App\FieldHolder\Community\Domain\Service;

/**
 * A parish found by proximity: the distance is the one of its nearest place.
 */
final readonly class NearbyParish
{
    public function __construct(
        public string $id,
        /** In km */
        public float $distance,
    ) {
    }
}
