<?php

declare(strict_types=1);

namespace App\Tests\FieldHolder\Place\Acceptance;

use App\Field\Domain\Enum\FieldCommunity;
use App\Field\Domain\Enum\FieldPlace;
use App\Field\Domain\Enum\FieldReliability;
use App\Field\Domain\Model\Field;
use App\FieldHolder\Community\Domain\Enum\CommunityType;
use App\FieldHolder\Community\Domain\Model\Community;
use App\FieldHolder\Community\Domain\Service\SearchHelperInterface;
use App\FieldHolder\Place\Application\PlaceSearchIndexer;
use App\FieldHolder\Place\Domain\Enum\PlaceState;
use App\FieldHolder\Place\Domain\Model\Place;
use App\Shared\Domain\Enum\SearchIndex;
use App\Tests\Field\DummyFactory\DummyFieldFactory;
use App\Tests\FieldHolder\Community\DummyFactory\DummyCommunityFactory;
use App\Tests\FieldHolder\Place\DummyFactory\DummyPlaceFactory;
use App\Tests\Helper\AcceptanceTestHelper;
use Doctrine\Common\Collections\ArrayCollection;
use Zenstruck\Foundry\Test\Factories;

/**
 * @see \App\FieldHolder\Place\Infrastructure\Symfony\IndexPlacesCommand
 */
final class IndexPlacesCommandTest extends AcceptanceTestHelper
{
    use Factories;

    private SearchHelperInterface $searchHelper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->searchHelper = self::getContainer()->get(SearchHelperInterface::class);
    }

    public function testTheIndexIsRebuiltFromTheDatabase(): void
    {
        $parish = $this->community(CommunityType::PARISH);
        $otherParish = $this->community(CommunityType::PARISH);
        // A more reliable agent moved the place from the diocese to the parishes
        $place = $this->place([
            [FieldPlace::NAME, 'Église Saint-Jean', FieldReliability::MEDIUM],
            [FieldPlace::PARENT_COMMUNITIES, new ArrayCollection([$this->community(CommunityType::DIOCESE)]), FieldReliability::LOW],
            [FieldPlace::PARENT_COMMUNITIES, new ArrayCollection([$parish, $otherParish]), FieldReliability::HIGH],
        ]);
        $withoutParish = $this->place([]);
        $deleted = $this->place([[FieldPlace::STATE, PlaceState::DELETED->value, FieldReliability::HIGH]]);
        $notLocated = DummyPlaceFactory::createOne();
        $this->em->clear();
        // The index is out of date: it misses documents, and has some of a place which no longer exists
        $this->searchHelper->deleteIndex(SearchIndex::PLACE);
        $this->searchHelper->createIndex(SearchIndex::PLACE);
        $this->searchHelper->putMapping(SearchIndex::PLACE);
        $this->searchHelper->bulkIndex(SearchIndex::PLACE, ['stale'], [['placeId' => 'stale', 'location' => ['lat' => 0.0, 'lon' => 0.0]]]);

        $this->runCommand('app:index:places');

        $documents = $this->indexedDocuments();
        self::assertEqualsCanonicalizing(
            ["{$place->id}_{$parish->id}", "{$place->id}_{$otherParish->id}", (string) $withoutParish->id],
            array_keys($documents),
        );
        self::assertSame('Église Saint-Jean', $documents["{$place->id}_{$parish->id}"]['name']);
        self::assertNotContains((string) $deleted->id, array_column($documents, 'placeId'));
        self::assertNotContains((string) $notLocated->id, array_column($documents, 'placeId'));

        // The incremental indexing builds the same documents
        $this->em->clear();
        $places = array_map(fn (Place $place): ?Place => $this->em->find(Place::class, $place->id), [$place, $withoutParish, $deleted, $notLocated]);
        self::assertEquals($documents, self::getContainer()->get(PlaceSearchIndexer::class)->documents(array_filter($places)));
    }

    /**
     * @return array<string, array<string, mixed>> the sources, indexed by document id
     */
    private function indexedDocuments(): array
    {
        $this->searchHelper->refresh(SearchIndex::PLACE);
        $results = $this->searchHelper->search(SearchIndex::PLACE, ['query' => ['match_all' => (object) []], 'size' => 100]);

        $documents = [];
        foreach ($results['hits']['hits'] as $hit) {
            $documents[$hit['_id']] = $hit['_source'];
        }

        return $documents;
    }

    private function community(CommunityType $type): Community
    {
        return DummyCommunityFactory::createOne([
            'fields' => [DummyFieldFactory::createOne(['name' => FieldCommunity::TYPE->value, 'stringVal' => $type->value])],
        ]);
    }

    /**
     * A place located in Lyon.
     *
     * @param list<array{FieldPlace, mixed, string}> $values names, values and reliabilities
     */
    private function place(array $values): Place
    {
        $values = [[FieldPlace::LATITUDE, 45.76, FieldReliability::MEDIUM], [FieldPlace::LONGITUDE, 4.83, FieldReliability::MEDIUM], ...$values];
        $fields = [];
        foreach ($values as [$name, $value, $reliability]) {
            $fields[] = DummyFieldFactory::createOne(['name' => $name->value, Field::getPropertyName($name) => $value, 'reliability' => $reliability]);
        }

        return DummyPlaceFactory::createOne(['fields' => $fields]);
    }
}
