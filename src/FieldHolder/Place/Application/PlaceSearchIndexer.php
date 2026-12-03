<?php

declare(strict_types=1);

namespace App\FieldHolder\Place\Application;

use App\FieldHolder\Community\Domain\Model\Community;
use App\FieldHolder\Community\Domain\Service\SearchHelperInterface;
use App\FieldHolder\Place\Domain\Model\Place;
use App\FieldHolder\Place\Domain\Repository\PlaceRepositoryInterface;
use App\Shared\Domain\Enum\SearchIndex;
use Symfony\Component\Uid\Uuid;

final readonly class PlaceSearchIndexer
{
    public function __construct(
        private SearchHelperInterface $searchHelper,
        private PlaceRepositoryInterface $placeRepo,
    ) {
    }

    public function index(Place ...$places): void
    {
        $ids = array_values(array_filter(array_map(static fn (Place $place): ?Uuid => $place->id, $places)));
        if ([] === $ids) {
            return;
        }

        // Loads the parent communities at once, instead of one query per place
        $this->placeRepo->addSelectField()->addSelectParentCommunities()->ofIds($ids)->asCollection();
        $placeDocuments = $this->documents($places);
        $deletions = [];
        foreach ($ids as $id) {
            if (!isset($placeDocuments[$id->toString()])) {
                $deletions[] = ['index' => SearchIndex::PLACE, 'id' => $id->toString()];
            }
        }

        $documents = [];
        foreach ($placeDocuments as $id => $body) {
            $documents[] = ['index' => SearchIndex::PLACE, 'id' => $id, 'body' => $body];
        }

        $this->searchHelper->bulkWrite($documents, $deletions);
    }

    /**
     * @param iterable<Place> $places
     *
     * @return array<string, array{placeId: string, parishIds: list<string>, location: array{lat: float, lon: float}}> indexed by place id
     */
    public function documents(iterable $places): array
    {
        $documents = [];
        foreach ($places as $place) {
            $id = $place->id?->toString();
            $location = $place->location();
            if (null === $id || null === $location || $place->isDeleted()) {
                continue;
            }

            $documents[$id] = [
                'placeId' => $id,
                'parishIds' => array_values(array_filter(array_map(
                    static fn (Community $community): ?string => $community->id?->toString(),
                    $place->parentCommunities(),
                ))),
                'location' => $location,
            ];
        }

        return $documents;
    }
}
