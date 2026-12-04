<?php

declare(strict_types=1);

namespace App\Admin\Application;

use App\Admin\Domain\Model\Commune;
use App\FieldHolder\Community\Application\NearbyParishSearch;
use App\FieldHolder\Community\Domain\Enum\CommunityType;
use App\FieldHolder\Community\Domain\Repository\CommunityRepositoryInterface;
use App\FieldHolder\Community\Domain\Service\NearbyPlace;
use App\FieldHolder\Community\Domain\Service\SearchServiceInterface;
use App\FieldHolder\Place\Domain\Model\Place;
use App\FieldHolder\Place\Domain\Repository\PlaceRepositoryInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The places around a commune, grouped by parish in the order of the API: the admin sees the parishes the apps
 * suggest, and why. The places belonging to none of these parishes come last.
 */
final readonly class NearbyPlacesSearch
{
    /** Parishes per page */
    public const int PAGE_SIZE = 20;

    /** In km: the default one of the API among them */
    public const array RADII = [2.0, 5.0, NearbyParishSearch::DEFAULT_RADIUS, 20.0, NearbyParishSearch::MAX_RADIUS];

    /** index.max_result_window of Elasticsearch */
    public const int MAX_PLACES = 10_000;

    /** The places without parish shown, the nearest ones */
    public const int MAX_PLACES_WITHOUT_PARISH = 100;

    public function __construct(
        private NearbyParishSearch $nearbyParishSearch,
        private CommunityRepositoryInterface $communityRepo,
        private SearchServiceInterface $searchService,
        private PlaceRepositoryInterface $placeRepo,
        private CommunityLabeler $communityLabeler,
    ) {
    }

    /**
     * @param float $radius in km, up to NearbyParishSearch::MAX_RADIUS
     */
    public function search(Commune $commune, float $radius, int $page): NearbyPlacesPage
    {
        // The same parishes as the API, the zip codes of the commune completing them
        $parishDistances = $this->activeParishes($this->nearbyParishSearch->find($commune->latitude, $commune->longitude, $radius, $commune->zipcodes));
        // All the places of the radius, even for a page of 20 parishes: the places without parish are those in no
        // parish of any page
        $documents = $this->searchService->searchNearbyPlaces($commune->latitude, $commune->longitude, $radius, self::MAX_PLACES);

        $documentsByParish = [];
        $documentsWithoutParish = [];
        foreach ($documents as $document) {
            // Including the places which only belong to parishes left out of the results (deleted ones, for instance)
            $parishIds = array_filter($document->parishIds, static fn (string $parishId): bool => array_key_exists($parishId, $parishDistances));
            foreach ($parishIds as $parishId) {
                $documentsByParish[$parishId][] = $document;
            }
            if ([] === $parishIds) {
                $documentsWithoutParish[] = $document;
            }
        }

        $parishIds = array_keys($parishDistances);
        $lastPage = max(1, (int) ceil(count($parishIds) / self::PAGE_SIZE));
        $page = max(1, min($page, $lastPage));
        $pageParishIds = array_slice($parishIds, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
        $shownWithoutParish = $page === $lastPage ? array_slice($documentsWithoutParish, 0, self::MAX_PLACES_WITHOUT_PARISH) : [];

        $shownDocuments = $shownWithoutParish;
        foreach ($pageParishIds as $parishId) {
            array_push($shownDocuments, ...$documentsByParish[$parishId] ?? []);
        }
        $places = $this->loadPlaces($shownDocuments);
        $parishNames = $this->communityLabeler->labels($pageParishIds);

        $rowsWithoutParish = self::rows($shownWithoutParish, $places);
        // On the last page only, as the places they count
        $hiddenWithoutParish = $page === $lastPage ? count($documentsWithoutParish) - count($shownWithoutParish) : 0;

        $groups = [];
        foreach ($pageParishIds as $parishId) {
            $groups[] = new NearbyPlaceGroup($parishId, $parishNames[$parishId] ?? null, $parishDistances[$parishId], self::rows($documentsByParish[$parishId] ?? [], $places));
        }

        return new NearbyPlacesPage(
            parishes: $groups,
            // Not when its places were all deleted meanwhile
            withoutParish: [] !== $rowsWithoutParish || $hiddenWithoutParish > 0
                ? new NearbyPlaceGroup(null, null, null, $rowsWithoutParish, $hiddenWithoutParish)
                : null,
            parishCount: count($parishIds),
            page: $page,
            lastPage: $lastPage,
            truncated: self::MAX_PLACES === count($documents),
        );
    }

    /**
     * The active parishes, as the API keeps them.
     *
     * @param array<string, ?float> $parishDistances indexed by parish id
     *
     * @return array<string, ?float> in the same order
     */
    private function activeParishes(array $parishDistances): array
    {
        if ([] === $parishDistances) {
            return [];
        }

        $active = $this->communityRepo
            ->ofIds(array_map(Uuid::fromString(...), array_keys($parishDistances)))
            ->withType(CommunityType::PARISH->value)
            ->withActive()
            ->ids()
        ;

        return array_intersect_key($parishDistances, array_flip(array_map(static fn (Uuid $id): string => $id->toString(), $active)));
    }

    /**
     * The places of the documents, read in the database: the displayed values are the retained ones, and a place
     * deleted meanwhile is left out.
     *
     * @param list<NearbyPlace> $documents
     *
     * @return array<string, Place> indexed by id
     */
    private function loadPlaces(array $documents): array
    {
        $ids = [];
        foreach ($documents as $document) {
            $ids[$document->placeId] = Uuid::fromString($document->placeId);
        }
        if ([] === $ids) {
            return [];
        }

        $places = [];
        foreach ($this->placeRepo->addSelectField()->ofIds(array_values($ids)) as $place) {
            if ($place->id instanceof Uuid && !$place->isDeleted()) {
                $places[$place->id->toString()] = $place;
            }
        }

        return $places;
    }

    /**
     * @param list<NearbyPlace>    $documents
     * @param array<string, Place> $places
     *
     * @return list<NearbyPlaceRow>
     */
    private static function rows(array $documents, array $places): array
    {
        $rows = [];
        foreach ($documents as $document) {
            $place = $places[$document->placeId] ?? null;
            if (null === $place) {
                continue;
            }

            $rows[] = new NearbyPlaceRow(
                id: $document->placeId,
                name: PlaceLabeler::name($place),
                typeLabel: PlaceLabeler::typeLabel($place),
                isParishChurch: $place->isParishChurch(),
                distance: $document->distance,
            );
        }

        return $rows;
    }
}
