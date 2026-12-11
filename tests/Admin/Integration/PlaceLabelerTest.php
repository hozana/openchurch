<?php

declare(strict_types=1);

namespace App\Tests\Admin\Integration;

use App\Admin\Application\PlaceLabeler;
use App\Field\Domain\Enum\FieldPlace;
use App\FieldHolder\Place\Domain\Enum\PlaceType;
use App\FieldHolder\Place\Domain\Model\Place;
use App\FieldHolder\Place\Domain\Repository\PlaceRepositoryInterface;
use App\Tests\FieldHolder\Place\DummyFactory\DummyPlaceFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;

final class PlaceLabelerTest extends KernelTestCase
{
    use Factories;

    private PlaceLabeler $labeler;

    protected function setUp(): void
    {
        $this->labeler = new PlaceLabeler(self::getContainer()->get(PlaceRepositoryInterface::class));
    }

    public function testAPlaceIsLabelledByItsNameOrElseByItsId(): void
    {
        $named = DummyPlaceFactory::withValues([FieldPlace::NAME->value => 'Église Saint-Paul']);
        $unnamed = DummyPlaceFactory::withValues([FieldPlace::CITY->value => 'Lyon']);
        DummyPlaceFactory::withValues([FieldPlace::NAME->value => 'Chapelle non demandée']);

        self::assertEquals(
            [self::id($named) => 'Église Saint-Paul', self::id($unnamed) => self::id($unnamed)],
            $this->labeler->labels([self::id($named), 'not-an-id', self::id($unnamed)]),
        );
    }

    /**
     * An empty list of ids would select every place.
     */
    public function testNoValidIdLabelsNoPlace(): void
    {
        DummyPlaceFactory::withValues([FieldPlace::NAME->value => 'Église Saint-Paul']);

        self::assertSame([], $this->labeler->labels([]));
        self::assertSame([], $this->labeler->labels(['not-an-id']));
    }

    public function testTheTypeLabelIsTheOneOfAKnownType(): void
    {
        self::assertSame('Chapelle', PlaceLabeler::typeLabel(DummyPlaceFactory::withValues([FieldPlace::TYPE->value => PlaceType::CHAPEL->value])));
        self::assertNull(PlaceLabeler::typeLabel(DummyPlaceFactory::withValues([FieldPlace::TYPE->value => 'unknown'])));
        self::assertNull(PlaceLabeler::typeLabel(DummyPlaceFactory::withValues([FieldPlace::NAME->value => 'Église Saint-Paul'])));
    }

    private static function id(Place $place): string
    {
        return $place->id?->toString() ?? self::fail('A stored place has an id');
    }
}
