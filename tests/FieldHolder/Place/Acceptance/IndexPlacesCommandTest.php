<?php

declare(strict_types=1);

namespace App\Tests\FieldHolder\Place\Acceptance;

use App\Field\Domain\Enum\FieldPlace;
use App\Field\Domain\Enum\FieldReliability;
use App\FieldHolder\Community\Domain\Service\SearchHelperInterface;
use App\FieldHolder\Place\Application\PlaceSearchIndexer;
use App\FieldHolder\Place\Domain\Enum\PlaceState;
use App\FieldHolder\Place\Domain\Model\Place;
use App\Shared\Domain\Enum\SearchIndex;
use App\Tests\FieldHolder\Community\DummyFactory\DummyCommunityFactory;
use App\Tests\FieldHolder\Place\DummyFactory\DummyPlaceFactory;
use App\Tests\Helper\AcceptanceTestHelper;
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
        $place = DummyPlaceFactory::located([45.76, 4.83]);
        // The index is out of date: it misses documents, and has one of a place which no longer exists
        $this->searchHelper->deleteIndex(SearchIndex::PLACE);
        $this->searchHelper->createIndex(SearchIndex::PLACE);
        $this->searchHelper->putMapping(SearchIndex::PLACE);
        $this->searchHelper->bulkIndex(SearchIndex::PLACE, ['stale'], [['placeId' => 'stale', 'location' => ['lat' => 0.0, 'lon' => 0.0]]]);

        $this->runCommand('app:index:places');

        self::assertSame([(string) $place->id], array_keys($this->placeDocuments()));
    }

    /**
     * The full indexing and the incremental one must build the same documents, from the retained values.
     */
    public function testFullAndIncrementalIndexingAgree(): void
    {
        $parish = DummyCommunityFactory::parish();
        $otherParish = DummyCommunityFactory::parish();
        $place = DummyPlaceFactory::located([45.76, 4.83], [$parish, $otherParish], reliability: FieldReliability::HIGH);
        // A less trustable agent locates it in Paris, in another parish
        DummyPlaceFactory::addValues($place, [
            FieldPlace::LATITUDE->value => 48.85,
            FieldPlace::LONGITUDE->value => 2.35,
            FieldPlace::PARENT_COMMUNITIES->value => [DummyCommunityFactory::parish()],
        ], FieldReliability::LOW);
        $deleted = DummyPlaceFactory::located([45.76, 4.83], [$parish], [FieldPlace::STATE->value => PlaceState::DELETED->value]);
        $unlocated = DummyPlaceFactory::withValues([FieldPlace::LATITUDE->value => 45.76]);

        $this->runCommand('app:index:places');
        $fullDocuments = $this->placeDocuments();
        self::assertEquals([(string) $place->id => [
            'placeId' => (string) $place->id,
            'parishIds' => [(string) $parish->id, (string) $otherParish->id],
            'location' => ['lat' => 45.76, 'lon' => 4.83],
        ]], $fullDocuments);

        // Stale documents: the incremental indexing replaces or deletes them
        $ids = [(string) $place->id, (string) $deleted->id, (string) $unlocated->id];
        $this->searchHelper->bulkIndex(SearchIndex::PLACE, $ids, array_map(static fn (string $id): array => ['placeId' => $id, 'location' => ['lat' => 0.0, 'lon' => 0.0]], $ids));
        $this->searchHelper->refresh(SearchIndex::PLACE);
        self::getContainer()->get(PlaceSearchIndexer::class)->index(...array_map(fn (string $id): Place => $this->em->find(Place::class, $id), $ids));
        self::assertSame($fullDocuments, $this->placeDocuments());
    }
}
