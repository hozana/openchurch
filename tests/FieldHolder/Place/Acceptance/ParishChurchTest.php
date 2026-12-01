<?php

declare(strict_types=1);

namespace App\Tests\FieldHolder\Place\Acceptance;

use App\Agent\Domain\Model\Agent;
use App\Field\Domain\Enum\FieldCommunity;
use App\Field\Domain\Enum\FieldEngine;
use App\Field\Domain\Enum\FieldPlace;
use App\Field\Domain\Enum\FieldReliability;
use App\Field\Domain\Model\Field;
use App\FieldHolder\Community\Domain\Enum\CommunityType;
use App\FieldHolder\Community\Domain\Model\Community;
use App\FieldHolder\Place\Domain\Enum\PlaceDeletionReason;
use App\FieldHolder\Place\Domain\Enum\PlaceState;
use App\FieldHolder\Place\Domain\Model\Place;
use App\FieldHolder\Place\Domain\Repository\PlaceRepositoryInterface;
use App\Tests\Agent\DummyFactory\DummyAgentFactory;
use App\Tests\Field\DummyFactory\DummyFieldFactory;
use App\Tests\FieldHolder\Community\DummyFactory\DummyCommunityFactory;
use App\Tests\FieldHolder\Place\DummyFactory\DummyPlaceFactory;
use App\Tests\Helper\AcceptanceTestHelper;
use Doctrine\Common\Collections\ArrayCollection;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Test\Factories;

final class ParishChurchTest extends AcceptanceTestHelper
{
    use Factories;

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = DummyAgentFactory::createOne();
    }

    public function testThePlacesApiExposesWhetherAPlaceIsTheParishChurch(): void
    {
        $place = $this->placeOf($this->parish());

        $response = self::assertResponse($this->patchFields($place, [self::field(FieldPlace::IS_PARISH_CHURCH, true)]));
        self::assertSame([true], self::values($response, FieldPlace::IS_PARISH_CHURCH));

        $this->em->clear();
        $response = self::assertResponse($this->get("/places/{$place->id}"));
        self::assertSame([true], self::values($response, FieldPlace::IS_PARISH_CHURCH));

        // false is stored as such, not as a missing value
        $response = self::assertResponse($this->patchFields($place, [self::field(FieldPlace::IS_PARISH_CHURCH, false)]));
        self::assertSame([false], self::values($response, FieldPlace::IS_PARISH_CHURCH));
    }

    public function testASecondParishChurchIsRefused(): void
    {
        $parish = $this->parish();
        $parishChurch = $this->placeOf($parish);
        $other = $this->placeOf($parish);
        self::assertResponse($this->patchFields($parishChurch, [self::field(FieldPlace::IS_PARISH_CHURCH, true)]));
        $this->em->clear();

        self::assertRefused($this->patchFields($other, [self::field(FieldPlace::IS_PARISH_CHURCH, true)]), $parishChurch, $parish);

        // Once the current one is withdrawn, another place can become the parish church
        self::assertResponse($this->patchFields($parishChurch, [self::field(FieldPlace::IS_PARISH_CHURCH, false)]));
        $this->em->clear();
        self::assertResponse($this->patchFields($other, [self::field(FieldPlace::IS_PARISH_CHURCH, true)]));
    }

    public function testAParishChurchCannotMoveToAParishWhichHasOne(): void
    {
        $parish = $this->parish();
        $parishChurch = $this->placeOf($parish, isParishChurch: true);
        $formerParish = $this->parish();
        $moving = $this->placeOf($formerParish, isParishChurch: true);
        $this->em->clear();

        self::assertRefused($this->patchFields($moving, [self::field(FieldPlace::PARENT_COMMUNITIES, [(string) $parish->id])]), $parishChurch, $parish);

        // Nothing of the refused write is left
        $this->em->clear();
        $parents = self::placeRepository()->ofId($moving->id)?->parentCommunities() ?? [];
        self::assertSame([(string) $formerParish->id], array_map(static fn (Community $parent): string => (string) $parent->id, $parents));
    }

    public function testTheSynchroCannotMoveAParishChurchToAParishWhichHasOne(): void
    {
        $parish = $this->parish();
        DummyFieldFactory::createOne(['community' => $parish, 'name' => FieldCommunity::WIKIDATA_ID->value, 'intVal' => 1001]);
        $parishChurch = $this->placeOf($parish, isParishChurch: true);
        $moving = $this->placeOf($this->parish(), isParishChurch: true);
        DummyFieldFactory::createOne(['place' => $moving, 'name' => FieldPlace::WIKIDATA_ID->value, 'intVal' => 2001]);
        $joining = $this->placeOf($this->parish());
        DummyFieldFactory::createOne(['place' => $joining, 'name' => FieldPlace::WIKIDATA_ID->value, 'intVal' => 2002]);
        $this->em->clear();

        $entity = static fn (int $wikidataId): array => [
            self::field(FieldPlace::WIKIDATA_ID, $wikidataId),
            self::field(FieldPlace::PARENT_WIKIDATA_IDS, [1001]),
        ];
        $response = self::assertResponse($this->put('/places/upsert', 'secret', body: [
            'wikidataEntities' => [$entity(2001), $entity(2002)],
        ]));

        // The refused place is reported, and doesn't prevent the others from being written
        self::assertSame('Updated', $response[2002]);
        self::assertStringContainsString(
            sprintf('Place %s is already the parish church of parish %s', $parishChurch->id, $parish->id),
            (string) $response[2001],
        );

        // Nothing of the refused write is left
        $this->em->clear();
        self::assertSame([], self::placeRepository()->ofId($moving->id)?->getFieldsByName(FieldPlace::PARENT_COMMUNITIES)->filter(
            static fn (Field $field): bool => 'secret' === $field->agent->apiKey,
        )->toArray());
    }

    public function testTheOrderOfTheWrittenFieldsDoesNotMatter(): void
    {
        $parish = $this->parish();
        $parishChurch = $this->placeOf($parish, isParishChurch: true);
        $place = $this->placeOf($this->parish());
        $this->em->clear();

        // The place becomes a parish church before it moves to the parish
        self::assertRefused($this->patchFields($place, [
            self::field(FieldPlace::IS_PARISH_CHURCH, true),
            self::field(FieldPlace::PARENT_COMMUNITIES, [(string) $parish->id]),
        ]), $parishChurch, $parish);
    }

    public function testADeletedParishChurchCannotComeBackToAParishWhichHasOne(): void
    {
        $parish = $this->parish();
        $parishChurch = $this->placeOf($parish, isParishChurch: true);
        $deleted = $this->placeOf($parish, isParishChurch: true);
        DummyFieldFactory::createOne(['place' => $deleted, 'name' => FieldPlace::STATE->value, 'stringVal' => PlaceState::DELETED->value]);
        DummyFieldFactory::createOne(['place' => $deleted, 'name' => FieldPlace::DELETION_REASON->value, 'stringVal' => PlaceDeletionReason::DUPLICATE->value]);
        $this->em->clear();

        self::assertRefused($this->patchFields($deleted, [self::field(FieldPlace::STATE, PlaceState::ACTIVE->value)]), $parishChurch, $parish);
    }

    public function testAValueWhichIsNotRetainedIsAccepted(): void
    {
        $parish = $this->parish();
        $this->placeOf($parish, isParishChurch: true);
        $place = $this->placeOf($parish);
        // The most reliable agent says it is not the parish church
        DummyFieldFactory::createOne(['place' => $place, 'name' => FieldPlace::IS_PARISH_CHURCH->value, 'boolVal' => false, 'reliability' => FieldReliability::HIGH]);
        $this->em->clear();

        self::assertResponse($this->patchFields($place, [self::field(FieldPlace::IS_PARISH_CHURCH, true, FieldReliability::LOW)]));
    }

    public function testUnrelatedWritesAreNotCheckedAgainstAnExistingConflict(): void
    {
        $parish = $this->parish();
        $this->placeOf($parish, isParishChurch: true);
        $place = $this->placeOf($parish, isParishChurch: true);
        $this->em->clear();

        self::assertResponse($this->patchFields($place, [self::field(FieldPlace::NAME, 'Église Saint-Jean')]));
    }

    public function testOnlyBooleansAreAccepted(): void
    {
        $response = self::assertResponse(
            $this->patchFields(DummyPlaceFactory::createOne(), [self::field(FieldPlace::IS_PARISH_CHURCH, 'yes')]),
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );
        self::assertStringContainsString('Field isParishChurch expected value of type boolean', (string) $response['detail']);
    }

    private static function assertRefused(Response $response, Place $parishChurch, Community $parish): void
    {
        $content = self::assertResponse($response, Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString(
            sprintf('Place %s is already the parish church of parish %s: a parish has a single parish church.', $parishChurch->id, $parish->id),
            (string) $content['detail'],
        );
    }

    private static function placeRepository(): PlaceRepositoryInterface
    {
        return self::getContainer()->get(PlaceRepositoryInterface::class);
    }

    private function parish(): Community
    {
        return DummyCommunityFactory::createOne([
            'fields' => [DummyFieldFactory::createOne(['name' => FieldCommunity::TYPE->value, 'stringVal' => CommunityType::PARISH->value])],
        ]);
    }

    private function placeOf(Community $parish, bool $isParishChurch = false): Place
    {
        $place = DummyPlaceFactory::createOne();
        DummyFieldFactory::createOne(['place' => $place, 'name' => FieldPlace::PARENT_COMMUNITIES->value, 'communitiesVal' => new ArrayCollection([$parish])]);
        if ($isParishChurch) {
            DummyFieldFactory::createOne(['place' => $place, 'name' => FieldPlace::IS_PARISH_CHURCH->value, 'boolVal' => true]);
        }

        return $place;
    }

    /**
     * @param list<array<string, mixed>> $fields
     */
    private function patchFields(Place $place, array $fields): Response
    {
        return $this->patch("/places/{$place->id}", $this->agent->apiKey, body: ['fields' => $fields]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function field(FieldPlace $name, mixed $value, string $reliability = FieldReliability::HIGH): array
    {
        return [
            'name' => $name->value,
            'value' => $value,
            'reliability' => $reliability,
            'engine' => FieldEngine::HUMAN,
        ];
    }

    /**
     * @param array<mixed> $response
     *
     * @return list<mixed>
     */
    private static function values(array $response, FieldPlace $name): array
    {
        $values = [];
        foreach ($response['fields'] as $field) {
            if ($name->value === $field['name']) {
                $values[] = $field['value'];
            }
        }

        return $values;
    }
}
