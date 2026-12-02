<?php

declare(strict_types=1);

namespace App\Admin\Application;

use App\Admin\Domain\Model\Commune;
use App\Field\Domain\Enum\FieldPlace;
use App\FieldHolder\Community\Application\NearbyParishSearch;
use App\FieldHolder\Community\Domain\Service\NearbyPlace;
use App\FieldHolder\Community\Domain\Service\SearchServiceInterface;
use App\FieldHolder\Place\Domain\Enum\PlaceType;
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

    /** Elasticsearch refuses to return more hits than its index.max_result_window setting (10,000 by default) */
    public const int MAX_PLACES = 10_000;

    /** The places without parish shown, the nearest ones */
    public const int MAX_PLACES_WITHOUT_PARISH = 100;

    public function __construct(
        private NearbyParishSearch $nearbyParishSearch,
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
        $parishDistances = $this->nearbyParishSearch->find($commune->latitude, $commune->longitude, $radius, $commune->zipcodes);
        // All the documents of the radius, even for a page of 20 parishes: the places without parish are those having
        // none of their documents in a parish of any page
        $documents = $this->searchService->searchNearbyPlaces($commune->latitude, $commune->longitude, $radius, self::MAX_PLACES);

        $documentsByParish = [];
        $attachedPlaceIds = [];
        foreach ($documents as $document) {
            if (null !== $document->parishId && array_key_exists($document->parishId, $parishDistances)) {
                $documentsByParish[$document->parishId][] = $document;
                $attachedPlaceIds[$document->placeId] = true;
            }
        }
        // A place which only belongs to parishes left out of the results (deleted ones, for instance) is shown once
        $documentsWithoutParish = [];
        foreach ($documents as $document) {
            if (!isset($attachedPlaceIds[$document->placeId])) {
                $documentsWithoutParish[$document->placeId] ??= $document;
            }
        }

        $parishIds = array_keys($parishDistances);
        $lastPage = max(1, (int) ceil(count($parishIds) / self::PAGE_SIZE));
        $page = max(1, min($page, $lastPage));
        $pageParishIds = array_slice($parishIds, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
        $shownWithoutParish = $page === $lastPage ? array_slice(array_values($documentsWithoutParish), 0, self::MAX_PLACES_WITHOUT_PARISH) : [];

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
            if (Uuid::isValid($document->placeId)) {
                $ids[$document->placeId] = Uuid::fromString($document->placeId);
            }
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

            $name = $place->getMostTrustableFieldByName(FieldPlace::NAME)?->getValue();
            $type = $place->getMostTrustableFieldByName(FieldPlace::TYPE)?->getValue();
            $placeType = is_string($type) ? PlaceType::tryFrom($type) : null;
            $rows[] = new NearbyPlaceRow(
                id: $document->placeId,
                name: is_string($name) ? $name : null,
                typeLabel: null !== $placeType ? AdminPlaceTypes::label($placeType) : null,
                isParishChurch: $place->isParishChurch(),
                distance: $document->distance,
            );
        }

        return $rows;
    }
}
