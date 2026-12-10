<?php

declare(strict_types=1);

namespace App\Tests\FieldHolder\Place\Integration;

use App\Field\Domain\Enum\FieldCommunity;
use App\Field\Domain\Enum\FieldPlace;
use App\Field\Domain\Enum\FieldReliability;
use App\FieldHolder\Community\Domain\Enum\CommunityType;
use App\FieldHolder\Community\Domain\Model\Community;
use App\FieldHolder\Place\Domain\Enum\PlaceState;
use App\FieldHolder\Place\Domain\Model\Place;
use App\Tests\Agent\DummyFactory\DummyAgentFactory;
use App\Tests\Field\DummyFactory\DummyFieldFactory;
use App\Tests\FieldHolder\Community\DummyFactory\DummyCommunityFactory;
use App\Tests\FieldHolder\Place\DummyFactory\DummyPlaceFactory;
use Closure;
use Doctrine\Common\Collections\ArrayCollection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * @see Place::validateSingleParishChurch()
 */
final class SingleParishChurchTest extends KernelTestCase
{
    use Factories;

    private ValidatorInterface $validator;

    protected function setUp(): void
    {
        $this->validator = self::getContainer()->get(ValidatorInterface::class);
    }

    public function testAParishCannotGetASecondParishChurch(): void
    {
        $parish = $this->community(CommunityType::PARISH);
        $parishChurch = $this->place([$parish], isParishChurch: true);
        $other = $this->place([$parish], isParishChurch: true);

        $violations = $this->validate($other);

        self::assertSame([self::message($parishChurch, $parish)], self::messages($violations));
    }

    public function testEachParishOfThePlaceIsChecked(): void
    {
        $parish = $this->community(CommunityType::PARISH);
        $otherParish = $this->community(CommunityType::PARISH);
        $parishChurch = $this->place([$otherParish], isParishChurch: true);
        $place = $this->place([$parish, $otherParish], isParishChurch: true);

        self::assertSame([self::message($parishChurch, $otherParish)], self::messages($this->validate($place)));
    }

    /**
     * @param Closure(self): Place $place
     *
     * @dataProvider validPlaces
     * @dataProvider validPlacesDespiteLessReliableValues
     */
    public function testValidPlaces(Closure $place): void
    {
        self::assertCount(0, $this->validate($place($this)));
    }

    /**
     * @return iterable<string, array{Closure(self): Place}>
     */
    public static function validPlaces(): iterable
    {
        yield 'a single parish church' => [static function (self $test): Place {
            $parish = $test->community(CommunityType::PARISH);
            $test->place([$parish]);

            return $test->place([$parish], isParishChurch: true);
        }];
        yield 'a place which is not the parish church' => [static function (self $test): Place {
            $parish = $test->community(CommunityType::PARISH);
            $test->place([$parish], isParishChurch: true);

            return $test->place([$parish]);
        }];
        yield 'the parish churches of other parishes' => [static function (self $test): Place {
            $test->place([$test->community(CommunityType::PARISH)], isParishChurch: true);

            return $test->place([$test->community(CommunityType::PARISH)], isParishChurch: true);
        }];
        yield 'a deleted parish church' => [static function (self $test): Place {
            $parish = $test->community(CommunityType::PARISH);
            self::delete($test->place([$parish], isParishChurch: true));

            return $test->place([$parish], isParishChurch: true);
        }];
        yield 'a deleted place' => [static function (self $test): Place {
            $parish = $test->community(CommunityType::PARISH);
            $test->place([$parish], isParishChurch: true);
            $deleted = $test->place([$parish], isParishChurch: true);
            self::delete($deleted);

            return $deleted;
        }];
        yield 'the places of a diocese' => [static function (self $test): Place {
            $diocese = $test->community(CommunityType::DIOCESE);
            $test->place([$diocese], isParishChurch: true);

            return $test->place([$diocese], isParishChurch: true);
        }];
    }

    /**
     * Only the most reliable values count, both for the parish church and for the parishes.
     *
     * @return iterable<string, array{Closure(self): Place}>
     */
    public static function validPlacesDespiteLessReliableValues(): iterable
    {
        yield 'a parish church linked to the parish by a less reliable agent' => [static function (self $test): Place {
            $parish = $test->community(CommunityType::PARISH);
            $test->link($test->place([$test->community(CommunityType::PARISH)], isParishChurch: true), [$parish], FieldReliability::LOW);

            return $test->place([$parish], isParishChurch: true);
        }];
        yield 'a place linked to the parish by a less reliable agent' => [static function (self $test): Place {
            $parish = $test->community(CommunityType::PARISH);
            $test->place([$parish], isParishChurch: true);
            $place = $test->place([$test->community(CommunityType::PARISH)], isParishChurch: true);
            $test->link($place, [$parish], FieldReliability::LOW);

            return $place;
        }];
        yield 'a parish church according to a less reliable agent' => [static function (self $test): Place {
            $parish = $test->community(CommunityType::PARISH);
            $test->place([$parish], isParishChurch: true);
            $place = $test->place([$parish]);
            $place->addField(DummyFieldFactory::new()->withoutPersisting()->create([
                'name' => FieldPlace::IS_PARISH_CHURCH->value,
                'boolVal' => false,
                'reliability' => FieldReliability::HIGH,
            ]));
            $place->addField(DummyFieldFactory::new()->withoutPersisting()->create([
                'name' => FieldPlace::IS_PARISH_CHURCH->value,
                'boolVal' => true,
                'reliability' => FieldReliability::LOW,
                'agent' => DummyAgentFactory::new()->withoutPersisting()->create(),
            ]));

            return $place;
        }];
    }

    private function validate(Place $place): ConstraintViolationListInterface
    {
        return $this->validator->validate($place, groups: [Place::WRITE_GROUP]);
    }

    /**
     * @return list<string>
     */
    private static function messages(ConstraintViolationListInterface $violations): array
    {
        $messages = [];
        foreach ($violations as $violation) {
            $messages[] = (string) $violation->getMessage();
        }

        return $messages;
    }

    private static function message(Place $parishChurch, Community $parish): string
    {
        return sprintf('Place %s is already the parish church of parish %s: a parish has a single parish church.', $parishChurch->id, $parish->id);
    }

    private function community(CommunityType $type): Community
    {
        $community = DummyCommunityFactory::new()->withoutPersisting()->create();
        $community->id = Uuid::v7();
        $community->addField(DummyFieldFactory::new()->withoutPersisting()->create([
            'name' => FieldCommunity::TYPE->value,
            'stringVal' => $type->value,
        ]));

        return $community;
    }

    /**
     * @param list<Community> $parents
     */
    private function place(array $parents, bool $isParishChurch = false): Place
    {
        $place = DummyPlaceFactory::new()->withoutPersisting()->create();
        $place->id = Uuid::v7();
        $this->link($place, $parents, FieldReliability::MEDIUM);
        if ($isParishChurch) {
            $place->addField(DummyFieldFactory::new()->withoutPersisting()->create([
                'name' => FieldPlace::IS_PARISH_CHURCH->value,
                'boolVal' => true,
                'reliability' => FieldReliability::HIGH,
            ]));
        }

        return $place;
    }

    /**
     * Attaches the place to the communities, maintaining the inverse side as Doctrine does when loading it.
     *
     * @param list<Community> $parents
     */
    private function link(Place $place, array $parents, string $reliability): void
    {
        $field = DummyFieldFactory::new()->withoutPersisting()->create([
            'name' => FieldPlace::PARENT_COMMUNITIES->value,
            'communitiesVal' => new ArrayCollection($parents),
            'reliability' => $reliability,
            'agent' => DummyAgentFactory::new()->withoutPersisting()->create(),
        ]);
        $place->addField($field);
        foreach ($parents as $parent) {
            $parent->fieldsAsCommunitiesVal->add($field);
        }
    }

    private static function delete(Place $place): void
    {
        $place->addField(DummyFieldFactory::new()->withoutPersisting()->create([
            'name' => FieldPlace::STATE->value,
            'stringVal' => PlaceState::DELETED->value,
            'reliability' => FieldReliability::HIGH,
        ]));
    }
}
