<?php

declare(strict_types=1);

namespace App\Tests\FieldHolder\Community\Integration;

use App\FieldHolder\Community\Domain\Service\NearbyPlace;
use App\FieldHolder\Community\Domain\Service\SearchHelperInterface;
use App\FieldHolder\Community\Domain\Service\SearchServiceInterface;
use App\Shared\Domain\Enum\SearchIndex;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @see SearchServiceInterface::searchNearbyPlaces()
 */
final class NearbyPlacesIndexSearchTest extends KernelTestCase
{
    private const array BELLECOUR = [45.7578, 4.8320];

    private SearchHelperInterface $searchHelper;

    private SearchServiceInterface $searchService;

    protected function setUp(): void
    {
        $this->searchHelper = self::getContainer()->get(SearchHelperInterface::class);
        $this->searchService = self::getContainer()->get(SearchServiceInterface::class);
        $this->searchHelper->deleteIndex(SearchIndex::PLACE);
        $this->searchHelper->ensureIndex(SearchIndex::PLACE);
    }

    public function testEveryDocumentWithinTheRadiusIsFoundNearestFirst(): void
    {
        $this->index([
            ['cathedral', 'parish-b', 45.7608, 4.8272],
            // A place of two parishes: one document each
            ['saint-georges', 'parish-b', 45.7570, 4.8270],
            ['saint-georges', 'parish-a', 45.7570, 4.8270],
            ['fourviere', 'parish-a', 45.7623, 4.8225],
            ['hotel-dieu', null, 45.7578, 4.8360],
            // Out of the radius
            ['paris', 'parish-c', 48.8530, 2.3499],
        ]);

        $places = $this->search(10, 100);

        self::assertSame([
            ['hotel-dieu', null],
            ['saint-georges', 'parish-a'],
            ['saint-georges', 'parish-b'],
            ['cathedral', 'parish-b'],
            ['fourviere', 'parish-a'],
        ], self::documents($places));
        self::assertEqualsWithDelta(0.311, $places[0]->distance, 0.002);
        self::assertEqualsWithDelta(0.398, $places[1]->distance, 0.002);
        self::assertSame($places[1]->distance, $places[2]->distance);
        self::assertEqualsWithDelta(0.5, $places[3]->distance, 0.002);
        self::assertEqualsWithDelta(0.891, $places[4]->distance, 0.002);
    }

    public function testTheRadiusAndTheLimitAreKept(): void
    {
        $this->index([
            ['near', 'parish-a', 45.7608, 4.8272],
            // About 7.9 km away
            ['venissieux', 'parish-b', 45.6975, 4.8867],
            ['other', 'parish-c', 45.7623, 4.8225],
        ]);

        self::assertSame([['near', 'parish-a'], ['other', 'parish-c']], self::documents($this->search(5, 100)));
        self::assertSame([['near', 'parish-a']], self::documents($this->search(10, 1)));
    }

    /**
     * Ties are ordered by place, then by parish: the order doesn't change from a search to the next.
     */
    public function testTiesAreOrdered(): void
    {
        $this->index([
            ['place-b', 'parish-a', 45.76, 4.83],
            ['place-a', 'parish-c', 45.76, 4.83],
            ['place-a', 'parish-b', 45.76, 4.83],
            ['place-c', null, 45.76, 4.83],
        ]);

        self::assertSame(
            [['place-a', 'parish-b'], ['place-a', 'parish-c'], ['place-b', 'parish-a'], ['place-c', null]],
            self::documents($this->search(10, 100)),
        );
    }

    /**
     * Deleted places leave the index: the search still ignores one which a concurrent write would have left.
     */
    public function testDeletedPlacesAreIgnored(): void
    {
        $this->searchHelper->bulkIndex(SearchIndex::PLACE, ['deleted'], [
            ['placeId' => 'deleted', 'parishId' => null, 'location' => ['lat' => 45.76, 'lon' => 4.83], 'state' => 'deleted'],
        ]);
        $this->index([['active', null, 45.76, 4.83]]);

        self::assertSame([['active', null]], self::documents($this->search(10, 100)));
    }

    public function testThereIsNoPlaceNearbyWithoutIndex(): void
    {
        $this->searchHelper->deleteIndex(SearchIndex::PLACE);

        self::assertSame([], $this->search(10, 100));
    }

    /**
     * Around Bellecour.
     *
     * @return list<NearbyPlace>
     */
    private function search(float $radius, int $limit): array
    {
        return $this->searchService->searchNearbyPlaces(self::BELLECOUR[0], self::BELLECOUR[1], $radius, $limit);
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

    /**
     * @param list<NearbyPlace> $places
     *
     * @return list<array{string, ?string}>
     */
    private static function documents(array $places): array
    {
        return array_map(static fn (NearbyPlace $place): array => [$place->placeId, $place->parishId], $places);
    }
}
