<?php

declare(strict_types=1);

namespace App\Admin\Application;

final readonly class NearbyPlacesPage
{
    /**
     * @param list<NearbyPlaceGroup> $parishes      in the order of the API
     * @param ?NearbyPlaceGroup      $withoutParish on the last page only, when there is any
     * @param int                    $parishCount   the parishes of all the pages
     * @param bool                   $truncated     whether there are too many places within the radius to show them all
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
