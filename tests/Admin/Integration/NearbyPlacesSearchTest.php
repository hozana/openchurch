<?php

declare(strict_types=1);

namespace App\Tests\Admin\Integration;

use App\Admin\Application\CommunityLabeler;
use App\Admin\Application\NearbyPlaceRow;
use App\Admin\Application\NearbyPlacesSearch;
use App\Admin\Domain\Model\Commune;
use App\Field\Domain\Enum\FieldCommunity;
use App\Field\Domain\Enum\FieldPlace;
use App\FieldHolder\Community\Application\NearbyParishSearch;
use App\FieldHolder\Community\Domain\Enum\CommunityType;
use App\FieldHolder\Community\Domain\Model\Community;
use App\FieldHolder\Community\Domain\Repository\CommunityRepositoryInterface;
use App\FieldHolder\Community\Domain\Service\NearbyParish;
use App\FieldHolder\Community\Domain\Service\NearbyPlace;
use App\FieldHolder\Community\Domain\Service\SearchServiceInterface;
use App\FieldHolder\Place\Domain\Enum\PlaceState;
use App\FieldHolder\Place\Domain\Model\Place;
use App\FieldHolder\Place\Domain\Repository\PlaceRepositoryInterface;
use App\Tests\Field\DummyFactory\DummyFieldFactory;
use App\Tests\FieldHolder\Community\DummyFactory\DummyCommunityFactory;
use App\Tests\FieldHolder\Place\DummyFactory\DummyPlaceFactory;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The limits of the search, with the documents of the index stubbed: AdminPlaceTest covers the rest.
 */
final class NearbyPlacesSearchTest extends KernelTestCase
{
    use Factories;

    private const array LYON = ['69123', 'Lyon', ['69001'], 45.758, 4.8351, 519127];

    public function testOnlyTheNearestPlacesWithoutParishAreShown(): void
    {
        $documents = [];
        for ($i = 0; $i <= NearbyPlacesSearch::MAX_PLACES_WITHOUT_PARISH; ++$i) {
            $documents[] = new NearbyPlace(self::id($this->place("Lieu {$i}")), null, $i / 100);
        }

        $page = $this->nearbyPlacesSearch([], $documents)->search(new Commune(...self::LYON), 10, 1);

        self::assertNotNull($page->withoutParish);
        self::assertCount(NearbyPlacesSearch::MAX_PLACES_WITHOUT_PARISH, $page->withoutParish->places);
        self::assertSame(1, $page->withoutParish->hiddenPlaceCount);
        self::assertSame('Lieu 0', $page->withoutParish->places[0]->name);
        self::assertSame('Lieu 99', $page->withoutParish->places[99]->name);
        self::assertFalse($page->truncated);
    }

    public function testTooManyPlacesAreReported(): void
    {
        $documents = array_map(
            static fn (int $i): NearbyPlace => new NearbyPlace("not-stored-{$i}", null, $i / 1000),
            range(1, NearbyPlacesSearch::MAX_PLACES),
        );

        self::assertTrue($this->nearbyPlacesSearch([], $documents)->search(new Commune(...self::LYON), 50, 1)->truncated);
        self::assertFalse($this->nearbyPlacesSearch([], array_slice($documents, 1))->search(new Commune(...self::LYON), 50, 1)->truncated);
    }

    /**
     * The index is a copy of the database: a place deleted or removed meanwhile is left out.
     */
    public function testThePlacesAreReadInTheDatabase(): void
    {
        $parish = $this->parish('Paroisse Saint-Jean');
        $renamed = $this->place('Nouveau nom');
        $deleted = $this->place('Chapelle détruite', PlaceState::DELETED);
        $documents = [
            new NearbyPlace(self::id($renamed), self::id($parish), 0.2),
            new NearbyPlace(self::id($deleted), self::id($parish), 0.3),
            new NearbyPlace('0190a5b5-0000-7000-8000-000000000000', self::id($parish), 0.4),
            new NearbyPlace(self::id($deleted), null, 0.5),
        ];

        $page = $this->nearbyPlacesSearch([new NearbyParish(self::id($parish), 0.2)], $documents)->search(new Commune(...self::LYON), 10, 1);

        self::assertCount(1, $page->parishes);
        self::assertSame('Paroisse Saint-Jean', $page->parishes[0]->parishName);
        self::assertSame(0.2, $page->parishes[0]->distance);
        self::assertSame([['Nouveau nom', 0.2]], array_map(static fn (NearbyPlaceRow $row): array => [$row->name, $row->distance], $page->parishes[0]->places));
        self::assertSame(0, $page->parishes[0]->hiddenPlaceCount);
        self::assertNull($page->withoutParish, 'A place of a parish shown is not without parish');
    }

    /**
     * A place has a document per parish: when none of them is shown, the place is shown once without parish.
     */
    public function testAPlaceOfSeveralParishesLeftOutIsShownOnce(): void
    {
        $place = $this->place('Chapelle de deux paroisses supprimées');
        $documents = [
            new NearbyPlace(self::id($place), '0190a5b5-0000-7000-8000-00000000000a', 0.3),
            new NearbyPlace(self::id($place), '0190a5b5-0000-7000-8000-00000000000b', 0.3),
        ];

        $page = $this->nearbyPlacesSearch([], $documents)->search(new Commune(...self::LYON), 10, 1);

        self::assertSame([], $page->parishes);
        self::assertNotNull($page->withoutParish);
        self::assertSame([[self::id($place), 0.3]], array_map(static fn (NearbyPlaceRow $row): array => [$row->id, $row->distance], $page->withoutParish->places));
        self::assertSame(0, $page->withoutParish->hiddenPlaceCount);
    }

    public function testTheRadiiAreThoseOfTheApi(): void
    {
        self::assertContains(NearbyParishSearch::DEFAULT_RADIUS, NearbyPlacesSearch::RADII);
        self::assertSame(NearbyParishSearch::MAX_RADIUS, max(NearbyPlacesSearch::RADII));
    }

    /**
     * @param list<NearbyParish> $parishes
     * @param list<NearbyPlace>  $documents
     */
    private function nearbyPlacesSearch(array $parishes, array $documents): NearbyPlacesSearch
    {
        $searchService = $this->createStub(SearchServiceInterface::class);
        $searchService->method('searchNearestParishes')->willReturn($parishes);
        $searchService->method('searchNearbyPlaces')->willReturn($documents);
        $container = self::getContainer();
        $communityRepo = $container->get(CommunityRepositoryInterface::class);

        return new NearbyPlacesSearch(
            new NearbyParishSearch($searchService, $communityRepo, new NullLogger()),
            $searchService,
            $container->get(PlaceRepositoryInterface::class),
            new CommunityLabeler($communityRepo),
        );
    }

    private function parish(string $name): Community
    {
        return DummyCommunityFactory::createOne(['fields' => [
            DummyFieldFactory::createOne(['name' => FieldCommunity::TYPE->value, 'stringVal' => CommunityType::PARISH->value]),
            DummyFieldFactory::createOne(['name' => FieldCommunity::NAME->value, 'stringVal' => $name]),
        ]]);
    }

    private function place(string $name, ?PlaceState $state = null): Place
    {
        $fields = [DummyFieldFactory::createOne(['name' => FieldPlace::NAME->value, 'stringVal' => $name])];
        if ($state instanceof PlaceState) {
            $fields[] = DummyFieldFactory::createOne(['name' => FieldPlace::STATE->value, 'stringVal' => $state->value]);
        }

        return DummyPlaceFactory::createOne(['fields' => $fields]);
    }

    private static function id(Community|Place $holder): string
    {
        return $holder->id?->toString() ?? self::fail('A stored field holder has an id');
    }
}
