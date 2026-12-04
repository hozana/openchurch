<?php

declare(strict_types=1);

namespace App\FieldHolder\Community\Application;

use App\FieldHolder\Community\Domain\Enum\CommunityType;
use App\FieldHolder\Community\Domain\Exception\InvalidNearbySearchException;
use App\FieldHolder\Community\Domain\Repository\CommunityRepositoryInterface;
use App\FieldHolder\Community\Domain\Service\SearchServiceInterface;
use App\FieldHolder\Place\Domain\Model\Place;

/**
 * The parishes having a place within the radius, nearest first, then the active ones of the zip codes: the callers
 * keep the active parishes.
 */
final readonly class NearbyParishSearch
{
    /** In km */
    public const float DEFAULT_RADIUS = 10.0;

    /** In km */
    public const float MAX_RADIUS = 50.0;

    /** Far above the parishes within 50 km of Paris */
    public const int MAX_NEARBY_PARISHES = 2000;

    public function __construct(
        private SearchServiceInterface $searchService,
        private CommunityRepositoryInterface $communityRepo,
    ) {
    }

    /**
     * @param string       $near     "<latitude>,<longitude>"
     * @param list<string> $zipcodes
     *
     * @return array<string, ?float> the distances in km, indexed by parish id, in the order of the results: null for
     *                               the parishes found by zip code
     *
     * @throws InvalidNearbySearchException
     */
    public function search(string $near, ?string $radius, array $zipcodes): array
    {
        [$latitude, $longitude] = self::point($near);

        return $this->find($latitude, $longitude, self::radius($radius), $zipcodes);
    }

    /**
     * @param float        $radius   in km, greater than 0 and up to MAX_RADIUS
     * @param list<string> $zipcodes
     *
     * @return array<string, ?float> see search()
     */
    public function find(float $latitude, float $longitude, float $radius, array $zipcodes): array
    {
        $results = [];
        foreach ($this->searchService->searchNearbyParishes($latitude, $longitude, $radius, self::MAX_NEARBY_PARISHES) as $parish) {
            $results[$parish->id] = round($parish->distance, 2);
        }

        if ([] !== $zipcodes) {
            $byZipcode = $this->communityRepo
                ->withType(CommunityType::PARISH->value)
                ->withContactZipcodes($zipcodes)
                ->withActive()
                ->sortByName()
            ;
            foreach ($byZipcode as $parish) {
                $results[(string) $parish->id] ??= null;
            }
        }

        return $results;
    }

    /**
     * @return array{float, float}
     */
    private static function point(string $near): array
    {
        $coordinates = array_map(trim(...), explode(',', $near));
        if (2 !== count($coordinates) || !is_numeric($coordinates[0]) || !is_numeric($coordinates[1])
            || abs((float) $coordinates[0]) > Place::MAX_LATITUDE || abs((float) $coordinates[1]) > Place::MAX_LONGITUDE) {
            throw new InvalidNearbySearchException(sprintf('near must be a "<latitude>,<longitude>" position, "%s" given', $near));
        }

        return [(float) $coordinates[0], (float) $coordinates[1]];
    }

    private static function radius(?string $radius): float
    {
        if (null === $radius) {
            return self::DEFAULT_RADIUS;
        }

        if (!is_numeric($radius) || (float) $radius <= 0 || (float) $radius > self::MAX_RADIUS) {
            throw new InvalidNearbySearchException(sprintf('radius must be a number of km, greater than 0 and up to %s, "%s" given', self::MAX_RADIUS, $radius));
        }

        return (float) $radius;
    }
}
