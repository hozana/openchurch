<?php

declare(strict_types=1);

namespace App\Tests\FieldHolder\Place\Unit;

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

    public function testTheConflictsTellTheParishAndItsParishChurch(): void
    {
        $parish = $this->community(CommunityType::PARISH);
        $otherParish = $this->community(CommunityType::PARISH);
        $parishChurch = $this->place([$parish], isParishChurch: true);
        $otherParishChurch = $this->place([$otherParish], isParishChurch: true);
        $place = $this->place([$parish, $otherParish], isParishChurch: true);

        self::assertSame([[$parish, $parishChurch], [$otherParish, $otherParishChurch]], $place->parishChurchConflicts());
        self::assertSame([[$parish, $place]], $parishChurch->parishChurchConflicts());
        self::assertSame([], $this->place([$parish])->parishChurchConflicts(), 'Only a parish church conflicts');
    }

    public function testTheRuleIsOnlyCheckedOnTheWritesInvolvingIt(): void
    {
        $parish = $this->community(CommunityType::PARISH);
        $this->place([$parish], isParishChurch: true);
        $other = $this->place([$parish], isParishChurch: true);

        self::assertCount(0, $this->validator->validate($other));
    }

    public function testASingleParishChurchIsValid(): void
    {
        $parish = $this->community(CommunityType::PARISH);
        $parishChurch = $this->place([$parish], isParishChurch: true);
        $this->place([$parish]);

        self::assertCount(0, $this->validate($parishChurch));
    }

    public function testAPlaceWhichIsNotTheParishChurchIsValid(): void
    {
        $parish = $this->community(CommunityType::PARISH);
        $this->place([$parish], isParishChurch: true);

        self::assertCount(0, $this->validate($this->place([$parish])));
    }

    public function testEachParishOfThePlaceIsChecked(): void
    {
        $parish = $this->community(CommunityType::PARISH);
        $otherParish = $this->community(CommunityType::PARISH);
        $parishChurch = $this->place([$otherParish], isParishChurch: true);
        $place = $this->place([$parish, $otherParish], isParishChurch: true);

        self::assertSame([self::message($parishChurch, $otherParish)], self::messages($this->validate($place)));
    }

    public function testParishesOfOtherPlacesDoNotMatter(): void
    {
        $this->place([$this->community(CommunityType::PARISH)], isParishChurch: true);
        $place = $this->place([$this->community(CommunityType::PARISH)], isParishChurch: true);

        self::assertCount(0, $this->validate($place));
    }

    public function testADeletedParishChurchDoesNotCount(): void
    {
        $parish = $this->community(CommunityType::PARISH);
        $this->delete($this->place([$parish], isParishChurch: true));

        self::assertCount(0, $this->validate($this->place([$parish], isParishChurch: true)));
    }

    public function testADeletedPlaceIsNotAParishChurch(): void
    {
        $parish = $this->community(CommunityType::PARISH);
        $this->place([$parish], isParishChurch: true);
        $deleted = $this->place([$parish], isParishChurch: true);
        $this->delete($deleted);

        self::assertCount(0, $this->validate($deleted));
    }

    public function testOnlyTheRetainedParishesOfTheOtherPlacesCount(): void
    {
        $parish = $this->community(CommunityType::PARISH);
        // A less reliable agent links the parish church of another parish to this one
        $parishChurch = $this->place([$this->community(CommunityType::PARISH)], isParishChurch: true);
        $this->link($parishChurch, [$parish], FieldReliability::LOW);

        self::assertCount(0, $this->validate($this->place([$parish], isParishChurch: true)));
    }

    public function testOnlyTheRetainedParishesOfThePlaceCount(): void
    {
        $parish = $this->community(CommunityType::PARISH);
        $this->place([$parish], isParishChurch: true);
        $place = $this->place([$this->community(CommunityType::PARISH)], isParishChurch: true);
        $this->link($place, [$parish], FieldReliability::LOW);

        self::assertCount(0, $this->validate($place));
    }

    public function testOnlyTheRetainedValueMakesAParishChurch(): void
    {
        $parish = $this->community(CommunityType::PARISH);
        $this->place([$parish], isParishChurch: true);
        $place = $this->place([$parish]);
        // A less reliable agent than the one saying it isn't says it's the parish church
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

        self::assertFalse($place->isParishChurch());
        self::assertCount(0, $this->validate($place));
    }

    public function testOnlyParishesHaveASingleParishChurch(): void
    {
        $diocese = $this->community(CommunityType::DIOCESE);
        $this->place([$diocese], isParishChurch: true);

        self::assertCount(0, $this->validate($this->place([$diocese], isParishChurch: true)));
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

    private function delete(Place $place): void
    {
        $place->addField(DummyFieldFactory::new()->withoutPersisting()->create([
            'name' => FieldPlace::STATE->value,
            'stringVal' => PlaceState::DELETED->value,
            'reliability' => FieldReliability::HIGH,
        ]));
    }
}
