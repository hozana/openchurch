<?php

declare(strict_types=1);

namespace App\Admin\Application;

final readonly class NearbyPlacesPage
{
    /**
     * @param list<NearbyPlaceGroup> $parishes
     */
    public function __construct(
        public array $parishes,
        public ?NearbyPlaceGroup $withoutParish,
        public int $parishCount,
        public int $page,
        public int $lastPage,
        public bool $truncated,
    ) {
    }
}
