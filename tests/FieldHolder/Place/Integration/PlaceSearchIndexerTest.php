<?php

declare(strict_types=1);

namespace App\Tests\FieldHolder\Place\Integration;

use App\Field\Domain\Enum\FieldCommunity;
use App\Field\Domain\Enum\FieldPlace;
use App\Field\Domain\Enum\FieldReliability;
use App\Field\Domain\Model\Field;
use App\FieldHolder\Community\Domain\Enum\CommunityType;
use App\FieldHolder\Community\Domain\Model\Community;
use App\FieldHolder\Place\Application\PlaceSearchIndexer;
use App\FieldHolder\Place\Domain\Enum\PlaceState;
use App\FieldHolder\Place\Domain\Enum\PlaceType;
use App\FieldHolder\Place\Domain\Model\Place;
use App\Tests\Field\DummyFactory\DummyFieldFactory;
use App\Tests\FieldHolder\Community\DummyFactory\DummyCommunityFactory;
use App\Tests\FieldHolder\Place\DummyFactory\DummyPlaceFactory;
use Doctrine\Common\Collections\ArrayCollection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * @see PlaceSearchIndexer::documents()
 */
final class PlaceSearchIndexerTest extends KernelTestCase
{
    use Factories;

    private PlaceSearchIndexer $indexer;

    protected function setUp(): void
    {
        $this->indexer = self::getContainer()->get(PlaceSearchIndexer::class);
    }

    public function testALocatedPlaceHasADocumentPerParish(): void
    {
        $parish = self::community(CommunityType::PARISH);
        $otherParish = self::community(CommunityType::PARISH);
        $place = self::place(['name' => 'Église Saint-Jean', 'type' => PlaceType::CHURCH->value, 'state' => PlaceState::ACTIVE->value], [$parish, $otherParish]);

        $body = [
            'placeId' => (string) $place->id,
            'location' => ['lat' => 45.76, 'lon' => 4.83],
            'name' => 'Église Saint-Jean',
            'type' => PlaceType::CHURCH->value,
            'state' => PlaceState::ACTIVE->value,
        ];
        self::assertEquals([
            "{$place->id}_{$parish->id}" => ['parishId' => (string) $parish->id] + $body,
            "{$place->id}_{$otherParish->id}" => ['parishId' => (string) $otherParish->id] + $body,
        ], $this->documents($place));
    }

    public function testAPlaceWithoutParishHasASingleDocument(): void
    {
        $place = self::place([], [self::community(CommunityType::DIOCESE)]);

        $documents = $this->documents($place);

        self::assertSame([(string) $place->id], array_keys($documents));
        self::assertNull($documents[(string) $place->id]['parishId']);
        self::assertNull($documents[(string) $place->id]['name']);
    }

    public function testTheRetainedValuesAreIndexed(): void
    {
        $parish = self::community(CommunityType::PARISH);
        $place = self::place(['name' => 'Église Saint-Jean'], [$parish]);
        // Less reliable agents attach it to another parish, rename and move it
        self::field($place, FieldPlace::PARENT_COMMUNITIES, new ArrayCollection([self::community(CommunityType::PARISH)]), FieldReliability::LOW);
        self::field($place, FieldPlace::NAME, 'Chapelle Saint-Jean', FieldReliability::LOW);
        self::field($place, FieldPlace::LATITUDE, 48.85, FieldReliability::LOW);

        $documents = $this->documents($place);

        self::assertSame(["{$place->id}_{$parish->id}"], array_keys($documents));
        self::assertSame('Église Saint-Jean', $documents["{$place->id}_{$parish->id}"]['name']);
        self::assertSame(['lat' => 45.76, 'lon' => 4.83], $documents["{$place->id}_{$parish->id}"]['location']);
    }

    public function testAParishIsACommunityWhoseRetainedTypeIsParish(): void
    {
        $deanery = self::community(CommunityType::PARISH);
        // A more reliable agent says it's a deanery
        $deanery->addField(DummyFieldFactory::createOne(['community' => $deanery, 'name' => FieldCommunity::TYPE->value, 'stringVal' => CommunityType::DEANERY->value, 'reliability' => FieldReliability::HIGH]));
        $place = self::place([], [$deanery]);

        self::assertSame([(string) $place->id], array_keys($this->documents($place)));
    }

    public function testOnlyThePlacesWhichCanBeFoundByPositionAreIndexed(): void
    {
        $parish = self::community(CommunityType::PARISH);
        $deleted = self::place(['state' => PlaceState::DELETED->value], [$parish]);
        $withoutLongitude = self::place([], [$parish], location: false);
        self::field($withoutLongitude, FieldPlace::LATITUDE, 45.76);
        $outOfRange = self::place([], [$parish], location: false);
        self::field($outOfRange, FieldPlace::LATITUDE, 91.0);
        self::field($outOfRange, FieldPlace::LONGITUDE, 4.83);
        $located = self::place([], [$parish]);

        self::assertSame(["{$located->id}_{$parish->id}"], array_keys($this->documents($deleted, $withoutLongitude, $outOfRange, $located)));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function documents(Place ...$places): array
    {
        return $this->indexer->documents($places);
    }

    private static function community(CommunityType $type): Community
    {
        return DummyCommunityFactory::createOne([
            'fields' => [DummyFieldFactory::createOne(['name' => FieldCommunity::TYPE->value, 'stringVal' => $type->value])],
        ]);
    }

    /**
     * Located in Lyon unless told otherwise, with values of a reliable agent.
     *
     * @param array<string, string> $values  string values, indexed by field name
     * @param list<Community>       $parents
     */
    private static function place(array $values, array $parents, bool $location = true): Place
    {
        $place = DummyPlaceFactory::createOne();
        if ($location) {
            self::field($place, FieldPlace::LATITUDE, 45.76);
            self::field($place, FieldPlace::LONGITUDE, 4.83);
        }
        foreach ($values as $name => $value) {
            self::field($place, FieldPlace::from($name), $value);
        }
        if ([] !== $parents) {
            self::field($place, FieldPlace::PARENT_COMMUNITIES, new ArrayCollection($parents));
        }

        return $place;
    }

    private static function field(Place $place, FieldPlace $name, mixed $value, string $reliability = FieldReliability::MEDIUM): void
    {
        $place->addField(DummyFieldFactory::createOne([
            'place' => $place,
            'name' => $name->value,
            Field::getPropertyName($name) => $value,
            'reliability' => $reliability,
        ]));
    }
}
