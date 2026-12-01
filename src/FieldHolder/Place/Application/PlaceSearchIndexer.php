<?php

declare(strict_types=1);

namespace App\FieldHolder\Place\Application;

use App\Field\Domain\Enum\FieldCommunity;
use App\Field\Domain\Enum\FieldPlace;
use App\FieldHolder\Community\Domain\Enum\CommunityType;
use App\FieldHolder\Community\Domain\Repository\CommunityRepositoryInterface;
use App\FieldHolder\Community\Domain\Service\SearchHelperInterface;
use App\FieldHolder\Place\Domain\Model\Place;
use App\Shared\Domain\Enum\SearchIndex;
use Symfony\Component\Uid\Uuid;

/**
 * Builds the documents of the places index, from the retained values.
 *
 * Only the places which can be found by position are indexed: located and not deleted. Elasticsearch can only
 * collapse a search on a single valued field, so a place has one document per parish it belongs to (or a single
 * one when it belongs to none): a search collapsed by parish keeps the nearest place of each.
 * The name and the state of the parishes are read in the database by the searches, never in the index.
 */
final readonly class PlaceSearchIndexer
{
    public function __construct(
        private SearchHelperInterface $searchHelper,
        private CommunityRepositoryInterface $communityRepo,
    ) {
    }

    /**
     * Replaces the documents of the places by their current ones: a place which left a parish, was deleted or lost
     * its position leaves its former documents.
     *
     * The current documents are written before the former ones are deleted: should the deletion fail, a place is
     * stale rather than missing. Two concurrent writes of a place can still leave a stale document, until
     * app:index:places rebuilds the index.
     */
    public function index(Place ...$places): void
    {
        $placeIds = [];
        foreach ($places as $place) {
            if ($place->id instanceof Uuid) {
                $placeIds[$place->id->toString()] = true;
            }
        }
        if ([] === $placeIds) {
            return;
        }

        $documents = $this->documents($places);

        if ([] !== $documents) {
            // A missing index would be created by the first write, with a dynamic mapping: no geo_point
            $this->searchHelper->ensureIndex(SearchIndex::PLACE);

            $writes = [];
            foreach ($documents as $id => $body) {
                $writes[] = ['index' => SearchIndex::PLACE, 'id' => $id, 'body' => $body];
            }
            $this->searchHelper->bulkWrite($writes);
        }

        $formerDocuments = ['bool' => ['filter' => [['terms' => ['placeId' => array_keys($placeIds)]]]]];
        if ([] !== $documents) {
            $formerDocuments['bool']['must_not'] = [['ids' => ['values' => array_keys($documents)]]];
        }
        $this->searchHelper->deleteByQuery(SearchIndex::PLACE, $formerDocuments);
    }

    /**
     * @param iterable<Place> $places
     *
     * @return array<string, array{placeId: string, parishId: ?string, location: array{lat: float, lon: float}, name: ?string, type: ?string, state: ?string}> indexed by document id
     */
    public function documents(iterable $places): array
    {
        $located = [];
        foreach ($places as $place) {
            $location = self::location($place);
            if ($place->id instanceof Uuid && null !== $location && !$place->isDeleted()) {
                $located[] = ['place' => $place, 'id' => $place->id->toString(), 'location' => $location];
            }
        }
        $this->loadParents(array_column($located, 'place'));

        $documents = [];
        foreach ($located as ['place' => $place, 'id' => $placeId, 'location' => $location]) {
            $parishIds = self::parishIds($place);
            foreach ([] === $parishIds ? [null] : $parishIds as $parishId) {
                $documents[self::documentId($placeId, $parishId)] = [
                    'placeId' => $placeId,
                    'parishId' => $parishId,
                    'location' => $location,
                    'name' => self::string($place, FieldPlace::NAME),
                    'type' => self::string($place, FieldPlace::TYPE),
                    'state' => self::string($place, FieldPlace::STATE),
                ];
            }
        }

        return $documents;
    }

    public static function documentId(string $placeId, ?string $parishId): string
    {
        return null === $parishId ? $placeId : "{$placeId}_{$parishId}";
    }

    /**
     * @return array{lat: float, lon: float}|null null unless the retained coordinates are valid ones
     */
    private static function location(Place $place): ?array
    {
        $latitude = $place->getMostTrustableFieldByName(FieldPlace::LATITUDE)?->getValue();
        $longitude = $place->getMostTrustableFieldByName(FieldPlace::LONGITUDE)?->getValue();
        if (!is_float($latitude) || !is_float($longitude) || abs($latitude) > 90 || abs($longitude) > 180) {
            return null;
        }

        return ['lat' => $latitude, 'lon' => $longitude];
    }

    /**
     * The ids of the retained parent communities whose retained type is parish.
     *
     * @return list<string>
     */
    private static function parishIds(Place $place): array
    {
        $ids = [];
        foreach ($place->parentCommunities() as $community) {
            $type = $community->getMostTrustableFieldByName(FieldCommunity::TYPE)?->getValue();
            if ($community->id instanceof Uuid && CommunityType::PARISH->value === $type) {
                $ids[$community->id->toString()] = true;
            }
        }

        return array_keys($ids);
    }

    private static function string(Place $place, FieldPlace $name): ?string
    {
        $value = $place->getMostTrustableFieldByName($name)?->getValue();

        return is_string($value) ? $value : null;
    }

    /**
     * Loads the parent communities of the places, with their fields, in a single query.
     *
     * @param list<Place> $places
     */
    private function loadParents(array $places): void
    {
        $parentIds = [];
        foreach ($places as $place) {
            foreach ($place->parentCommunities() as $community) {
                if ($community->id instanceof Uuid) {
                    $parentIds[$community->id->toString()] = $community->id;
                }
            }
        }

        if ([] !== $parentIds) {
            $this->communityRepo->addSelectField()->ofIds(array_values($parentIds))->asCollection();
        }
    }
}
