<?php

declare(strict_types=1);

namespace App\FieldHolder\Community\Domain\Service;

use App\FieldHolder\Community\Domain\Model\Community;

interface SearchServiceInterface
{
    /**
     * @param bool $activeOnly whether to leave the deleted parishes out
     *
     * @return string[]
     */
    public function searchParishIds(string $text, ?string $dioceseId, int $limit, int $offset, bool $activeOnly = false): array;

    /**
     * Same search as searchParishIds(), also counting all the matching parishes.
     */
    public function searchParishes(string $text, ?string $dioceseId, int $limit, int $offset): SearchResult;

    /**
     * The parishes having a place within the radius, nearest first: the distance of a parish is the one of its nearest
     * place. At most $limit parishes.
     *
     * @param float $radius in km
     *
     * @return list<NearbyParish>
     */
    public function searchNearestParishes(float $latitude, float $longitude, float $radius, int $limit): array;

    /**
     * The places within the radius, nearest first, once per parish they belong to (or once when they belong to none).
     * At most $limit documents.
     *
     * @param float $radius in km
     *
     * @return list<NearbyPlace>
     */
    public function searchNearbyPlaces(float $latitude, float $longitude, float $radius, int $limit): array;

    public function findParish(string $id): ?Community;

    /**
     * @return string[]
     */
    public function searchDioceseIds(string $text, int $limit, int $offset): array;

    public function findDiocese(string $text): ?Community;

    /**
     * @return string[]
     */
    public function allDioceses(?int $limit = 100, ?int $offset = 0): array;

    /**
     * @return string[]
     */
    public function allParishes(?int $limit = 100, ?int $offset = 0): array;
}
