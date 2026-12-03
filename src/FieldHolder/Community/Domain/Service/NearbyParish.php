<?php

declare(strict_types=1);

namespace App\FieldHolder\Community\Domain\Service;

final readonly class NearbyParish
{
    public function __construct(
        public string $id,
        /** In km */
        public float $distance,
    ) {
    }
}
