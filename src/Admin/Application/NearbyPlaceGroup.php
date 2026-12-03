<?php

declare(strict_types=1);

namespace App\Admin\Application;

/**
 * The places of a parish within the radius, or those belonging to no parish found.
 */
final readonly class NearbyPlaceGroup
{
    /**
     * @param ?string              $parishId null for the places belonging to no parish found
     * @param ?float               $distance in km: null for a parish found by zip code
     * @param list<NearbyPlaceRow> $places   nearest first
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
