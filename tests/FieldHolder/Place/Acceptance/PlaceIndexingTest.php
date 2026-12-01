<?php

declare(strict_types=1);

namespace App\Tests\FieldHolder\Place\Acceptance;

use App\Agent\Domain\Model\Agent;
use App\Field\Domain\Enum\FieldCommunity;
use App\Field\Domain\Enum\FieldEngine;
use App\Field\Domain\Enum\FieldPlace;
use App\Field\Domain\Enum\FieldReliability;
use App\Field\Domain\Model\Field;
use App\FieldHolder\Community\Domain\Enum\CommunityType;
use App\FieldHolder\Community\Domain\Model\Community;
use App\FieldHolder\Community\Domain\Service\SearchHelperInterface;
use App\FieldHolder\Place\Domain\Enum\PlaceDeletionReason;
use App\FieldHolder\Place\Domain\Enum\PlaceState;
use App\FieldHolder\Place\Domain\Enum\PlaceType;
use App\FieldHolder\Place\Domain\Model\Place;
use App\FieldHolder\Place\Domain\Repository\PlaceRepositoryInterface;
use App\Shared\Domain\Enum\SearchIndex;
use App\Tests\Agent\DummyFactory\DummyAgentFactory;
use App\Tests\Field\DummyFactory\DummyFieldFactory;
use App\Tests\FieldHolder\Community\DummyFactory\DummyCommunityFactory;
use App\Tests\FieldHolder\Place\DummyFactory\DummyPlaceFactory;
use App\Tests\Helper\AcceptanceTestHelper;
use Doctrine\Common\Collections\ArrayCollection;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Test\Factories;

/**
 * @see \App\FieldHolder\Place\Infrastructure\Doctrine\DoctrinePlaceIndexingListener
 */
final class PlaceIndexingTest extends AcceptanceTestHelper
{
    use Factories;

    private const array LYON = ['lat' => 45.76, 'lon' => 4.83];

    private SearchHelperInterface $searchHelper;

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->searchHelper = self::getContainer()->get(SearchHelperInterface::class);
        $this->searchHelper->deleteIndex(SearchIndex::PLACE);
        $this->searchHelper->ensureIndex(SearchIndex::PLACE);
        $this->agent = DummyAgentFactory::createOne();
    }

    public function testACreatedPlaceIsIndexed(): void
    {
        $parish = $this->parish();

        $response = self::assertResponse($this->post('/places', $this->agent->apiKey, body: ['fields' => [
            self::field(FieldPlace::NAME, 'Église Saint-Jean'),
            self::field(FieldPlace::TYPE, PlaceType::CHURCH->value),
            self::field(FieldPlace::LATITUDE, self::LYON['lat']),
            self::field(FieldPlace::LONGITUDE, self::LYON['lon']),
            self::field(FieldPlace::PARENT_COMMUNITIES, [(string) $parish->id]),
        ]]));

        self::assertSame(["{$response['id']}_{$parish->id}" => [
            'placeId' => $response['id'],
            'parishId' => (string) $parish->id,
            'location' => self::LYON,
            'name' => 'Église Saint-Jean',
            'type' => PlaceType::CHURCH->value,
            'state' => null,
        ]], $this->indexedDocuments());
    }

    public function testAPlaceWhichMovesReplacesItsDocuments(): void
    {
        $formerParish = $this->parish();
        $place = $this->locatedPlace([$formerParish]);
        $parish = $this->parish();
        $otherParish = $this->parish();
        $this->em->clear();

        self::assertResponse($this->patchFields($place, [
            self::field(FieldPlace::PARENT_COMMUNITIES, [(string) $parish->id, (string) $otherParish->id]),
            self::field(FieldPlace::LATITUDE, 48.85),
        ]));

        $documents = $this->indexedDocuments();
        self::assertEqualsCanonicalizing(["{$place->id}_{$parish->id}", "{$place->id}_{$otherParish->id}"], array_keys($documents));
        self::assertSame(['lat' => 48.85, 'lon' => self::LYON['lon']], $documents["{$place->id}_{$parish->id}"]['location']);

        // Leaving every parish
        self::assertResponse($this->patchFields($place, [self::field(FieldPlace::PARENT_COMMUNITIES, [])]));
        self::assertSame([(string) $place->id], array_keys($this->indexedDocuments()));
    }

    public function testADeletedPlaceLeavesTheIndex(): void
    {
        $place = $this->locatedPlace([$this->parish()]);
        $kept = $this->locatedPlace([$this->parish()]);
        $this->em->clear();

        self::assertResponse($this->patchFields($place, [
            self::field(FieldPlace::STATE, PlaceState::DELETED->value),
            self::field(FieldPlace::DELETION_REASON, PlaceDeletionReason::DUPLICATE->value),
        ]));

        self::assertSame([(string) $kept->id], array_column($this->indexedDocuments(), 'placeId'));
    }

    public function testTheSynchroIndexesThePlacesItWrites(): void
    {
        $parish = $this->parish();
        DummyFieldFactory::createOne(['community' => $parish, 'name' => FieldCommunity::WIKIDATA_ID->value, 'intVal' => 1001]);
        $updated = $this->locatedPlace([]);
        DummyFieldFactory::createOne(['place' => $updated, 'name' => FieldPlace::WIKIDATA_ID->value, 'intVal' => 2001]);
        $this->em->clear();

        $entity = static fn (int $wikidataId): array => [
            self::field(FieldPlace::WIKIDATA_ID, $wikidataId),
            self::field(FieldPlace::LATITUDE, self::LYON['lat']),
            self::field(FieldPlace::LONGITUDE, self::LYON['lon']),
            self::field(FieldPlace::PARENT_WIKIDATA_IDS, [1001]),
        ];
        $response = self::assertResponse($this->put('/places/upsert', 'secret', body: [
            'wikidataEntities' => [$entity(2001), $entity(2002)],
        ]));
        self::assertSame([2001 => 'Updated', 2002 => 'Inserted'], $response);

        $inserted = $this->placeRepository()->withWikidataId(2002)->asCollection()->first();
        self::assertInstanceOf(Place::class, $inserted);
        self::assertEqualsCanonicalizing(["{$updated->id}_{$parish->id}", "{$inserted->id}_{$parish->id}"], array_keys($this->indexedDocuments()));
    }

    public function testAPlaceRefusedByTheSynchroKeepsItsDocuments(): void
    {
        $parish = $this->parish();
        DummyFieldFactory::createOne(['community' => $parish, 'name' => FieldCommunity::WIKIDATA_ID->value, 'intVal' => 1001]);
        $parishChurch = $this->locatedPlace([$parish], isParishChurch: true);
        $formerParish = $this->parish();
        $refused = $this->locatedPlace([$formerParish], isParishChurch: true);
        DummyFieldFactory::createOne(['place' => $refused, 'name' => FieldPlace::WIKIDATA_ID->value, 'intVal' => 2001]);
        $joining = $this->locatedPlace([]);
        DummyFieldFactory::createOne(['place' => $joining, 'name' => FieldPlace::WIKIDATA_ID->value, 'intVal' => 2002]);
        $this->em->clear();

        $entity = static fn (int $wikidataId): array => [
            self::field(FieldPlace::WIKIDATA_ID, $wikidataId),
            self::field(FieldPlace::LATITUDE, 48.85),
            self::field(FieldPlace::PARENT_WIKIDATA_IDS, [1001]),
        ];
        $response = self::assertResponse($this->put('/places/upsert', 'secret', body: [
            'wikidataEntities' => [$entity(2001), $entity(2002)],
        ]));
        self::assertSame('Updated', $response[2002]);
        self::assertStringContainsString('is already the parish church', (string) $response[2001]);

        $documents = $this->indexedDocuments();
        self::assertEqualsCanonicalizing(
            ["{$parishChurch->id}_{$parish->id}", "{$refused->id}_{$formerParish->id}", "{$joining->id}_{$parish->id}"],
            array_keys($documents),
        );
        self::assertSame(self::LYON, $documents["{$refused->id}_{$formerParish->id}"]['location']);
        self::assertSame(['lat' => 48.85, 'lon' => self::LYON['lon']], $documents["{$joining->id}_{$parish->id}"]['location']);
    }

    public function testARefusedWriteIsNotIndexed(): void
    {
        $parish = $this->parish();
        $this->locatedPlace([$parish], isParishChurch: true);
        $place = $this->locatedPlace([$this->parish()], isParishChurch: true);
        $this->em->clear();
        $before = $this->indexedDocuments();
        self::assertCount(2, $before);

        self::assertResponse(
            $this->patchFields($place, [self::field(FieldPlace::PARENT_COMMUNITIES, [(string) $parish->id])]),
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );

        self::assertSame($before, $this->indexedDocuments());
    }

    public function testOnlyTheIndexedFieldsReindexAPlace(): void
    {
        $place = $this->locatedPlace([]);
        $this->em->clear();
        $this->searchHelper->deleteByQuery(SearchIndex::PLACE, ['match_all' => (object) []]);

        self::assertResponse($this->patchFields($place, [self::field(FieldPlace::WEBSITE, 'https://example.org')]));
        self::assertSame([], $this->indexedDocuments());

        self::assertResponse($this->patchFields($place, [self::field(FieldPlace::NAME, 'Église Saint-Jean')]));
        self::assertSame([(string) $place->id], array_keys($this->indexedDocuments()));
    }

    public function testACommunityWhichStopsBeingAParishReindexesItsPlaces(): void
    {
        $community = $this->parish();
        $place = $this->locatedPlace([$community]);
        self::assertSame(["{$place->id}_{$community->id}"], array_keys($this->indexedDocuments()));
        $this->em->clear();

        self::assertResponse($this->patch("/communities/{$community->id}", $this->agent->apiKey, body: ['fields' => [
            self::field(FieldCommunity::TYPE, CommunityType::DEANERY->value),
        ]]));

        self::assertSame([(string) $place->id], array_keys($this->indexedDocuments()));
    }

    public function testACommunityWhichBecomesAParishReindexesItsPlaces(): void
    {
        $deanery = DummyCommunityFactory::createOne([
            'fields' => [DummyFieldFactory::createOne(['name' => FieldCommunity::TYPE->value, 'stringVal' => CommunityType::DEANERY->value])],
        ]);
        $place = $this->locatedPlace([$deanery]);
        self::assertSame([(string) $place->id], array_keys($this->indexedDocuments()));
        $this->em->clear();

        self::assertResponse($this->patch("/communities/{$deanery->id}", $this->agent->apiKey, body: ['fields' => [
            self::field(FieldCommunity::TYPE, CommunityType::PARISH->value),
        ]]));

        self::assertSame(["{$place->id}_{$deanery->id}"], array_keys($this->indexedDocuments()));
    }

    /**
     * Unlike the communities index, the places index follows the synchro's writes.
     */
    public function testACommunityWhichTheSynchroMakesAParishReindexesItsPlaces(): void
    {
        $deanery = DummyCommunityFactory::createOne([
            'fields' => [
                DummyFieldFactory::createOne(['name' => FieldCommunity::TYPE->value, 'stringVal' => CommunityType::DEANERY->value]),
                DummyFieldFactory::createOne(['name' => FieldCommunity::WIKIDATA_ID->value, 'intVal' => 1001]),
            ],
        ]);
        $place = $this->locatedPlace([$deanery]);
        $this->em->clear();

        self::assertResponse($this->put('/communities/upsert', 'secret', body: ['wikidataEntities' => [[
            self::field(FieldCommunity::WIKIDATA_ID, 1001),
            self::field(FieldCommunity::TYPE, CommunityType::PARISH->value),
        ]]]));

        self::assertSame(["{$place->id}_{$deanery->id}"], array_keys($this->indexedDocuments()));
    }

    /**
     * A write would otherwise create the index with a dynamic mapping, where the location isn't a geo_point.
     */
    public function testAMissingIndexIsCreatedWithItsMapping(): void
    {
        $this->searchHelper->deleteIndex(SearchIndex::PLACE);

        $place = $this->locatedPlace([]);

        self::assertSame([(string) $place->id], array_keys($this->indexedDocuments()));
        // A geo query fails on a location which isn't a geo_point
        $results = $this->searchHelper->search(SearchIndex::PLACE, [
            'query' => ['geo_distance' => ['distance' => '1km', 'location' => self::LYON]],
        ]);
        self::assertSame((string) $place->id, $results['hits']['hits'][0]['_source']['placeId'] ?? null);
    }

    /**
     * The index serves the search of the nearest parishes: the places in the radius, sorted by distance, keeping the
     * nearest one of each parish.
     */
    public function testTheNearestPlaceOfEachParishCanBeSearched(): void
    {
        $fourviere = $this->parish();
        $saintJean = $this->parish();
        $this->locatedPlace([$fourviere], ['lat' => 45.7623, 'lon' => 4.8225]); // Basilique de Fourvière
        $cathedral = $this->locatedPlace([$saintJean, $fourviere], ['lat' => 45.7608, 'lon' => 4.8272]); // Cathédrale Saint-Jean
        $georges = $this->locatedPlace([$saintJean], ['lat' => 45.7570, 'lon' => 4.8270]); // Église Saint-Georges
        $this->locatedPlace([$this->parish()], ['lat' => 48.8530, 'lon' => 2.3499]); // Notre-Dame de Paris
        $this->searchHelper->refresh(SearchIndex::PLACE);

        $bellecour = ['lat' => 45.7578, 'lon' => 4.8320];
        $results = $this->searchHelper->search(SearchIndex::PLACE, [
            'query' => ['bool' => ['filter' => [['geo_distance' => ['distance' => '10km', 'location' => $bellecour]]]]],
            'sort' => [['_geo_distance' => ['location' => $bellecour, 'order' => 'asc', 'unit' => 'km']]],
            'collapse' => ['field' => 'parishId'],
        ]);

        $hits = array_map(static fn (array $hit): array => [$hit['_source']['parishId'], $hit['_source']['placeId']], $results['hits']['hits']);
        self::assertSame([
            [(string) $saintJean->id, (string) $georges->id],
            [(string) $fourviere->id, (string) $cathedral->id],
        ], $hits);
    }

    /**
     * @return array<string, array<string, mixed>> the sources, indexed by document id, sorted by id
     */
    private function indexedDocuments(): array
    {
        $this->searchHelper->refresh(SearchIndex::PLACE);
        $results = $this->searchHelper->search(SearchIndex::PLACE, ['query' => ['match_all' => (object) []], 'size' => 100]);

        $documents = [];
        foreach ($results['hits']['hits'] as $hit) {
            $documents[$hit['_id']] = $hit['_source'];
        }
        ksort($documents);

        return $documents;
    }

    private function placeRepository(): PlaceRepositoryInterface
    {
        return self::getContainer()->get(PlaceRepositoryInterface::class);
    }

    private function parish(): Community
    {
        return DummyCommunityFactory::createOne([
            'fields' => [DummyFieldFactory::createOne(['name' => FieldCommunity::TYPE->value, 'stringVal' => CommunityType::PARISH->value])],
        ]);
    }

    /**
     * @param list<Community>               $parishes
     * @param array{lat: float, lon: float} $location
     */
    private function locatedPlace(array $parishes, array $location = self::LYON, bool $isParishChurch = false): Place
    {
        $values = [
            FieldPlace::LATITUDE->value => $location['lat'],
            FieldPlace::LONGITUDE->value => $location['lon'],
            FieldPlace::PARENT_COMMUNITIES->value => new ArrayCollection($parishes),
            FieldPlace::IS_PARISH_CHURCH->value => $isParishChurch,
        ];
        $fields = [];
        foreach ($values as $name => $value) {
            $fields[] = DummyFieldFactory::createOne(['name' => $name, Field::getPropertyName(FieldPlace::from($name)) => $value]);
        }

        // Attached all at once, as an API write does: the place is indexed with all its fields
        $place = DummyPlaceFactory::createOne(['fields' => $fields]);

        return $place;
    }

    /**
     * @param list<array<string, mixed>> $fields
     */
    private function patchFields(Place $place, array $fields): Response
    {
        return $this->patch("/places/{$place->id}", $this->agent->apiKey, body: ['fields' => $fields]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function field(FieldPlace|FieldCommunity $name, mixed $value): array
    {
        return [
            'name' => $name->value,
            'value' => $value,
            'reliability' => FieldReliability::HIGH,
            'engine' => FieldEngine::HUMAN,
        ];
    }
}
