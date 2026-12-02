<?php

declare(strict_types=1);

namespace App\Admin\Application;

final readonly class NearbyPlaceRow
{
    public function __construct(
        public string $id,
        public ?string $name,
        public ?string $typeLabel,
        public bool $isParishChurch,
        /** In km */
        public float $distance,
    ) {
    }
}
