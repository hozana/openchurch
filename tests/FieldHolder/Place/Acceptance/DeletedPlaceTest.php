<?php

declare(strict_types=1);

namespace App\Tests\FieldHolder\Place\Acceptance;

use App\Admin\Domain\Model\AdminUser;
use App\Field\Domain\Enum\FieldEngine;
use App\Field\Domain\Enum\FieldPlace;
use App\Field\Domain\Enum\FieldReliability;
use App\Field\Domain\Model\Field;
use App\FieldHolder\Community\Domain\Service\SearchHelperInterface;
use App\FieldHolder\Place\Application\PlaceSearchIndexer;
use App\FieldHolder\Place\Domain\Enum\PlaceDeletionReason;
use App\FieldHolder\Place\Domain\Enum\PlaceState;
use App\FieldHolder\Place\Domain\Model\Place;
use App\Shared\Domain\Enum\SearchIndex;
use App\Tests\Admin\DummyFactory\DummyAdminUserFactory;
use App\Tests\Agent\DummyFactory\DummyAgentFactory;
use App\Tests\Field\DummyFactory\DummyFieldFactory;
use App\Tests\FieldHolder\Place\DummyFactory\DummyPlaceFactory;
use App\Tests\Helper\AcceptanceTestHelper;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Test\Factories;

/**
 * A place the admins deleted leaves the API, and the synchro doesn't bring it back.
 */
final class DeletedPlaceTest extends AcceptanceTestHelper
{
    use Factories;

    private const int WIKIDATA_ID = 2981;

    private SearchHelperInterface $searchHelper;

    private Place $deleted;

    private Place $active;

    protected function setUp(): void
    {
        parent::setUp();
        $this->searchHelper = self::getContainer()->get(SearchHelperInterface::class);
        $this->searchHelper->deleteIndex(SearchIndex::PLACE);
        $this->searchHelper->ensureIndex(SearchIndex::PLACE);

        $scraper = DummyAgentFactory::createOne(['name' => 'scraper']);
        $scraperField = static fn (FieldPlace $name, mixed $value): Field => DummyFieldFactory::createOne([
            'name' => $name->value,
            Field::getPropertyName($name) => $value,
            'agent' => $scraper,
            'engine' => FieldEngine::SCRAPER,
            'reliability' => FieldReliability::HIGH,
        ]);
        $adminAgent = DummyAdminUserFactory::createOne()->agent;
        $adminField = static fn (FieldPlace $name, string $value): Field => DummyFieldFactory::createOne([
            'name' => $name->value,
            'stringVal' => $value,
            'agent' => $adminAgent,
            'engine' => FieldEngine::HUMAN,
            'reliability' => FieldReliability::HIGH,
        ]);

        $this->deleted = DummyPlaceFactory::createOne(['fields' => [
            $scraperField(FieldPlace::WIKIDATA_ID, self::WIKIDATA_ID),
            $scraperField(FieldPlace::NAME, 'Chapelle détruite'),
            $scraperField(FieldPlace::LATITUDE, 45.76),
            $scraperField(FieldPlace::LONGITUDE, 4.83),
            $adminField(FieldPlace::STATE, PlaceState::DELETED->value),
            $adminField(FieldPlace::DELETION_REASON, PlaceDeletionReason::DESTROYED->value),
        ]]);
        $this->active = DummyPlaceFactory::createOne(['fields' => [$scraperField(FieldPlace::NAME, 'Église Saint-Paul')]]);
    }

    public function testTheListLeavesDeletedPlacesOut(): void
    {
        $response = self::assertResponse($this->get('/places'), Response::HTTP_OK);

        self::assertSame([$this->active->id?->toString()], array_column($response, 'id'));
    }

    /**
     * As for the communities, a deleted place can still be read by its id: its state tells it is deleted.
     */
    public function testADeletedPlaceCanStillBeReadByItsId(): void
    {
        $response = self::assertResponse($this->get("/places/{$this->deleted->id}"), Response::HTTP_OK);

        self::assertIsArray($response['fields']);
        self::assertContains(
            ['name' => 'state', 'value' => 'deleted'],
            array_map(static fn (array $field): array => ['name' => $field['name'], 'value' => $field['value']], $response['fields']),
        );
    }

    /**
     * The synchro finds the place by its Wikidata id: it updates it, without inserting it again. Even a state it
     * would give doesn't win over the one of the admins, a human value of the same reliability.
     */
    public function testTheSynchroDoesNotBringADeletedPlaceBack(): void
    {
        // A stale document, as a failed indexing could leave: the write of the synchro removes it
        $documentId = PlaceSearchIndexer::documentId((string) $this->deleted->id?->toString(), null);
        $this->searchHelper->bulkIndex(SearchIndex::PLACE, [$documentId], [
            ['placeId' => $this->deleted->id?->toString(), 'parishId' => null, 'location' => ['lat' => 45.76, 'lon' => 4.83]],
        ]);
        $this->searchHelper->refresh(SearchIndex::PLACE);
        self::assertNotNull($this->searchHelper->getDocument(SearchIndex::PLACE, $documentId));

        $response = self::assertResponse($this->put('/places/upsert', 'secret', body: [
            'wikidataEntities' => [[
                self::payload(FieldPlace::WIKIDATA_ID, self::WIKIDATA_ID),
                self::payload(FieldPlace::NAME, 'Chapelle Saint-Roch'),
                self::payload(FieldPlace::STATE, PlaceState::ACTIVE->value),
            ]],
        ]), Response::HTTP_OK);

        self::assertSame([self::WIKIDATA_ID => 'Updated'], $response);
        $this->em->clear();
        $places = $this->em->getRepository(Place::class)->findAll();
        self::assertCount(2, $places, 'No place is inserted');
        $place = $this->em->find(Place::class, $this->deleted->id);
        self::assertInstanceOf(Place::class, $place);
        self::assertSame('Chapelle Saint-Roch', $place->getMostTrustableFieldByName(FieldPlace::NAME)?->getValue());
        self::assertTrue($place->isDeleted());
        self::assertSame(AdminUser::AGENT_NAME, $place->getMostTrustableFieldByName(FieldPlace::STATE)?->agent->name);

        // Reindexed after the write, the place has no document
        $this->searchHelper->refresh(SearchIndex::PLACE);
        self::assertNull($this->searchHelper->getDocument(SearchIndex::PLACE, $documentId));
        self::assertSame([$this->active->id?->toString()], array_column(self::assertResponse($this->get('/places'), Response::HTTP_OK), 'id'));
    }

    /**
     * @return array<string, mixed>
     */
    private static function payload(FieldPlace $name, string|int $value): array
    {
        return [
            'name' => $name->value,
            'value' => $value,
            'reliability' => FieldReliability::HIGH,
            'source' => 'wikidata',
            'engine' => FieldEngine::SCRAPER,
        ];
    }
}
