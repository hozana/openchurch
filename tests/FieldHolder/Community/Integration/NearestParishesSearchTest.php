<?php

declare(strict_types=1);

namespace App\Tests\FieldHolder\Community\Integration;

use App\FieldHolder\Community\Domain\Service\NearbyParish;
use App\FieldHolder\Community\Domain\Service\SearchHelperInterface;
use App\FieldHolder\Community\Domain\Service\SearchServiceInterface;
use App\Shared\Domain\Enum\SearchIndex;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @see SearchServiceInterface::searchNearestParishes()
 */
final class NearestParishesSearchTest extends KernelTestCase
{
    private SearchHelperInterface $searchHelper;

    private SearchServiceInterface $searchService;

    protected function setUp(): void
    {
        $this->searchHelper = self::getContainer()->get(SearchHelperInterface::class);
        $this->searchService = self::getContainer()->get(SearchServiceInterface::class);
        $this->searchHelper->deleteIndex(SearchIndex::PLACE);
        $this->searchHelper->ensureIndex(SearchIndex::PLACE);
    }

    public function testTheNearestPlaceOfEachParishMakesItsDistance(): void
    {
        $this->index([
            ['a', 'parish-b', 45.7608, 4.8272],
            ['b', 'parish-b', 45.7570, 4.8270],
            ['c', 'parish-a', 45.7623, 4.8225],
            // Without parish
            ['d', null, 45.7578, 4.8320],
            // Out of the radius
            ['e', 'parish-c', 48.8530, 2.3499],
        ]);

        $parishes = $this->searchService->searchNearestParishes(45.7578, 4.8320, 10, 10);

        self::assertSame(['parish-b', 'parish-a'], array_map(static fn (NearbyParish $parish): string => $parish->id, $parishes));
        self::assertEqualsWithDelta(0.398, $parishes[0]->distance, 0.002);
        self::assertEqualsWithDelta(0.891, $parishes[1]->distance, 0.002);
    }

    public function testTiesAreOrderedByParishAndTheLimitIsKept(): void
    {
        // A place of three parishes
        $this->index([['a', 'parish-c', 45.76, 4.83], ['a', 'parish-a', 45.76, 4.83], ['a', 'parish-b', 45.76, 4.83]]);

        $parishes = $this->searchService->searchNearestParishes(45.7578, 4.8320, 10, 2);

        self::assertSame(['parish-a', 'parish-b'], array_map(static fn (NearbyParish $parish): string => $parish->id, $parishes));
    }

    /**
     * Deleted places leave the index: the search still ignores one which a concurrent write would have left.
     */
    public function testDeletedPlacesAreIgnored(): void
    {
        $this->searchHelper->bulkIndex(SearchIndex::PLACE, ['deleted_parish-a'], [
            ['placeId' => 'deleted', 'parishId' => 'parish-a', 'location' => ['lat' => 45.76, 'lon' => 4.83], 'state' => 'deleted'],
        ]);
        $this->index([['active', 'parish-b', 45.76, 4.83]]);

        self::assertSame(['parish-b'], array_map(static fn (NearbyParish $parish): string => $parish->id, $this->searchService->searchNearestParishes(45.7578, 4.8320, 10, 10)));
    }

    public function testThereIsNoParishNearbyWithoutIndex(): void
    {
        $this->searchHelper->deleteIndex(SearchIndex::PLACE);

        self::assertSame([], $this->searchService->searchNearestParishes(45.7578, 4.8320, 10, 10));
    }

    /**
     * @param list<array{string, ?string, float, float}> $places ids, parish ids and positions
     */
    private function index(array $places): void
    {
        $ids = $bodies = [];
        foreach ($places as [$placeId, $parishId, $latitude, $longitude]) {
            $ids[] = null === $parishId ? $placeId : "{$placeId}_{$parishId}";
            $bodies[] = ['placeId' => $placeId, 'parishId' => $parishId, 'location' => ['lat' => $latitude, 'lon' => $longitude]];
        }
        $this->searchHelper->bulkIndex(SearchIndex::PLACE, $ids, $bodies);
        $this->searchHelper->refresh(SearchIndex::PLACE);
    }
}
