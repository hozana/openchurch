<?php

declare(strict_types=1);

namespace App\Admin\Application;

/**
 * The places of a parish within the radius, or those belonging to no parish found.
 */
final readonly class NearbyPlaceGroup
{
    /**
     * @param ?string              $parishId         null for the places belonging to no parish found
     * @param ?float               $distance         in km, the one of the parish for the API: null for a parish found by
     *                                               zip code
     * @param list<NearbyPlaceRow> $places           nearest first
     * @param int                  $hiddenPlaceCount the farther places of the group, left out of $places
     */
    public function __construct(
        public ?string $parishId,
        public ?string $parishName,
        public ?float $distance,
        public array $places,
        public int $hiddenPlaceCount = 0,
    ) {
    }
}
