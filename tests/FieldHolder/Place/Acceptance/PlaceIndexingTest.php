<?php

declare(strict_types=1);

namespace App\Tests\FieldHolder\Place\Acceptance;

use App\Agent\Domain\Model\Agent;
use App\Field\Domain\Enum\FieldCommunity;
use App\Field\Domain\Enum\FieldPlace;
use App\FieldHolder\Community\Domain\Service\SearchHelperInterface;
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
use Zenstruck\Foundry\Test\Factories;

/**
 * @see \App\Field\Infrastructure\Doctrine\DoctrineFieldListener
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
        $this->searchHelper->createIndex(SearchIndex::PLACE);
        $this->searchHelper->putMapping(SearchIndex::PLACE);
        $this->agent = DummyAgentFactory::createOne();
    }

    public function testACreatedPlaceIsIndexed(): void
    {
        $parish = DummyCommunityFactory::parish();

        $response = self::assertResponse($this->post('/places', $this->agent->apiKey, body: ['fields' => [
            self::field(FieldPlace::NAME, 'Église Saint-Jean'),
            self::field(FieldPlace::TYPE, PlaceType::CHURCH->value),
            self::field(FieldPlace::LATITUDE, self::LYON['lat']),
            self::field(FieldPlace::LONGITUDE, self::LYON['lon']),
            self::field(FieldPlace::PARENT_COMMUNITIES, [(string) $parish->id]),
        ]]));

        self::assertSame([$response['id'] => [
            'placeId' => $response['id'],
            'parishIds' => [(string) $parish->id],
            'location' => self::LYON,
        ]], $this->placeDocuments());
    }

    public function testAPlaceWhichMovesIsReindexed(): void
    {
        $formerParish = DummyCommunityFactory::parish();
        $place = DummyPlaceFactory::located([self::LYON['lat'], self::LYON['lon']], [$formerParish]);
        $parish = DummyCommunityFactory::parish();
        $otherParish = DummyCommunityFactory::parish();
        $this->em->clear();

        self::assertResponse($this->patchPlaceFields($place, $this->agent, [
            self::field(FieldPlace::PARENT_COMMUNITIES, [(string) $parish->id, (string) $otherParish->id]),
            self::field(FieldPlace::LATITUDE, 48.85),
        ]));

        $document = $this->placeDocuments()[(string) $place->id];
        self::assertEqualsCanonicalizing([(string) $parish->id, (string) $otherParish->id], $document['parishIds']);
        self::assertSame(['lat' => 48.85, 'lon' => self::LYON['lon']], $document['location']);

        // Deleted, it leaves the index
        self::assertResponse($this->patchPlaceFields($place, $this->agent, [self::field(FieldPlace::STATE, PlaceState::DELETED->value)]));
        self::assertSame([], $this->placeDocuments());
    }

    public function testTheSynchroIndexesThePlacesItWrites(): void
    {
        $parish = DummyCommunityFactory::parish();
        DummyFieldFactory::createOne(['community' => $parish, 'name' => FieldCommunity::WIKIDATA_ID->value, 'intVal' => 1001]);
        $updated = DummyPlaceFactory::located([self::LYON['lat'], self::LYON['lon']], []);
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
        self::assertEqualsCanonicalizing([(string) $updated->id, (string) $inserted->id], array_keys($this->placeDocuments()));
    }

    public function testOnlyTheIndexedFieldsReindexAPlace(): void
    {
        $place = DummyPlaceFactory::located([self::LYON['lat'], self::LYON['lon']], []);
        $this->em->clear();
        $this->searchHelper->deleteIndex(SearchIndex::PLACE);
        $this->searchHelper->createIndex(SearchIndex::PLACE);
        $this->searchHelper->putMapping(SearchIndex::PLACE);

        self::assertResponse($this->patchPlaceFields($place, $this->agent, [self::field(FieldPlace::WEBSITE, 'https://example.org')]));
        self::assertSame([], $this->placeDocuments());

        self::assertResponse($this->patchPlaceFields($place, $this->agent, [self::field(FieldPlace::LATITUDE, 45.76)]));
        self::assertSame([(string) $place->id], array_keys($this->placeDocuments()));
    }

    private function placeRepository(): PlaceRepositoryInterface
    {
        return self::getContainer()->get(PlaceRepositoryInterface::class);
    }
}
