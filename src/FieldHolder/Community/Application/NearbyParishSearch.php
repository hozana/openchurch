<?php

declare(strict_types=1);

namespace App\FieldHolder\Community\Application;

use App\FieldHolder\Community\Domain\Enum\CommunityType;
use App\FieldHolder\Community\Domain\Exception\InvalidNearbySearchException;
use App\FieldHolder\Community\Domain\Model\Community;
use App\FieldHolder\Community\Domain\Repository\CommunityRepositoryInterface;
use App\FieldHolder\Community\Domain\Service\SearchServiceInterface;
use InvalidArgumentException;
use LogicException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The parishes near a point: those having an active place within the radius, nearest first, then those whose contact
 * zip code is one of the given ones. Deleted parishes are left out: their state is read in the database, the index
 * only knows the places.
 * The index shows the writes of the places after its refresh, within a second.
 */
final readonly class NearbyParishSearch
{
    /** In km */
    public const float DEFAULT_RADIUS = 10.0;

    /** In km */
    public const float MAX_RADIUS = 50.0;

    /** Bound of the parishes found by proximity, far above the parishes of a 50 km radius around Paris */
    public const int MAX_NEARBY_PARISHES = 2000;

    public function __construct(
        private SearchServiceInterface $searchService,
        private CommunityRepositoryInterface $communityRepo,
        private LoggerInterface $logger,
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
     * Same search as search(), from a valid position.
     *
     * @param float        $radius   in km, greater than 0 and up to MAX_RADIUS
     * @param list<string> $zipcodes
     *
     * @return array<string, ?float> the distances in km, indexed by parish id, in the order of the results: null for
     *                               the parishes found by zip code
     */
    public function find(float $latitude, float $longitude, float $radius, array $zipcodes): array
    {
        if ($radius <= 0 || $radius > self::MAX_RADIUS) {
            throw new InvalidArgumentException(sprintf('The radius must be greater than 0 and up to %s km, %s given.', self::MAX_RADIUS, $radius));
        }

        $nearby = $this->searchService->searchNearestParishes($latitude, $longitude, $radius, self::MAX_NEARBY_PARISHES);
        if (self::MAX_NEARBY_PARISHES === count($nearby)) {
            // The position of the user is personal data: it isn't logged
            $this->logger->warning('A search of the nearby parishes within {radius} km reached its bound of {max}: the farthest ones are left out', [
                'radius' => $radius,
                'max' => self::MAX_NEARBY_PARISHES,
            ]);
        }
        $distances = [];
        foreach ($nearby as $parish) {
            $distances[$parish->id] = round($parish->distance, 2);
        }

        $results = [];
        if ([] !== $distances) {
            $active = $this->communityRepo
                ->ofIds(array_map(Uuid::fromString(...), array_keys($distances)))
                ->withType(CommunityType::PARISH->value)
                ->withActive()
            ;
            // ofIds() keeps the order of the ids: nearest first
            foreach ($active as $parish) {
                $id = self::id($parish);
                $results[$id] = $distances[$id] ?? null;
            }
        }

        if ([] !== $zipcodes) {
            $byZipcode = $this->communityRepo
                ->withType(CommunityType::PARISH->value)
                ->withContactZipcodes($zipcodes)
                ->withActive()
                ->sortByName()
            ;
            foreach ($byZipcode as $parish) {
                $results[self::id($parish)] ??= null;
            }
        }

        return $results;
    }

    /**
     * @return array{float, float}
     */
    private static function point(string $near): array
    {
        $coordinates = explode(',', $near);
        if (2 !== count($coordinates) || !is_numeric(trim($coordinates[0])) || !is_numeric(trim($coordinates[1]))) {
            throw new InvalidNearbySearchException(sprintf('near must be "<latitude>,<longitude>", "%s" given', $near));
        }

        $latitude = (float) trim($coordinates[0]);
        $longitude = (float) trim($coordinates[1]);
        if (abs($latitude) > 90 || abs($longitude) > 180) {
            throw new InvalidNearbySearchException(sprintf('near must be a valid position, "%s" given', $near));
        }

        return [$latitude, $longitude];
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

    private static function id(Community $community): string
    {
        return $community->id?->toString() ?? throw new LogicException('A stored parish has an id');
    }
}
