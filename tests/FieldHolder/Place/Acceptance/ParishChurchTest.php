<?php

declare(strict_types=1);

namespace App\Tests\FieldHolder\Place\Acceptance;

use App\Agent\Domain\Model\Agent;
use App\Field\Domain\Enum\FieldCommunity;
use App\Field\Domain\Enum\FieldPlace;
use App\Field\Domain\Model\Field;
use App\FieldHolder\Community\Domain\Model\Community;
use App\FieldHolder\Place\Domain\Model\Place;
use App\FieldHolder\Place\Domain\Repository\PlaceRepositoryInterface;
use App\Tests\Agent\DummyFactory\DummyAgentFactory;
use App\Tests\Field\DummyFactory\DummyFieldFactory;
use App\Tests\FieldHolder\Community\DummyFactory\DummyCommunityFactory;
use App\Tests\FieldHolder\Place\DummyFactory\DummyPlaceFactory;
use App\Tests\Helper\AcceptanceTestHelper;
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
        $place = DummyPlaceFactory::withValues([FieldPlace::PARENT_COMMUNITIES->value => [DummyCommunityFactory::parish()]]);

        $response = self::assertResponse($this->patchPlaceFields($place, $this->agent, [self::field(FieldPlace::IS_PARISH_CHURCH, true)]));
        self::assertSame([true], self::values($response, FieldPlace::IS_PARISH_CHURCH));

        $this->em->clear();
        $response = self::assertResponse($this->get("/places/{$place->id}"));
        self::assertSame([true], self::values($response, FieldPlace::IS_PARISH_CHURCH));

        // false is stored as such, not as a missing value
        $response = self::assertResponse($this->patchPlaceFields($place, $this->agent, [self::field(FieldPlace::IS_PARISH_CHURCH, false)]));
        self::assertSame([false], self::values($response, FieldPlace::IS_PARISH_CHURCH));
    }

    public function testASecondParishChurchIsRefused(): void
    {
        $parish = DummyCommunityFactory::parish();
        $parishChurch = DummyPlaceFactory::withValues([FieldPlace::PARENT_COMMUNITIES->value => [$parish]]);
        $other = DummyPlaceFactory::withValues([FieldPlace::PARENT_COMMUNITIES->value => [$parish]]);
        self::assertResponse($this->patchPlaceFields($parishChurch, $this->agent, [self::field(FieldPlace::IS_PARISH_CHURCH, true)]));
        $this->em->clear();

        self::assertRefused($this->patchPlaceFields($other, $this->agent, [self::field(FieldPlace::IS_PARISH_CHURCH, true)]), $parishChurch, $parish);

        // Once the current one is withdrawn, another place can become the parish church
        self::assertResponse($this->patchPlaceFields($parishChurch, $this->agent, [self::field(FieldPlace::IS_PARISH_CHURCH, false)]));
        $this->em->clear();
        self::assertResponse($this->patchPlaceFields($other, $this->agent, [self::field(FieldPlace::IS_PARISH_CHURCH, true)]));
    }

    public function testTheSynchroCannotMoveAParishChurchToAParishWhichHasOne(): void
    {
        $parish = DummyCommunityFactory::parish();
        DummyFieldFactory::createOne(['community' => $parish, 'name' => FieldCommunity::WIKIDATA_ID->value, 'intVal' => 1001]);
        $parishChurch = DummyPlaceFactory::withValues([FieldPlace::PARENT_COMMUNITIES->value => [$parish], FieldPlace::IS_PARISH_CHURCH->value => true]);
        $moving = DummyPlaceFactory::withValues([FieldPlace::PARENT_COMMUNITIES->value => [DummyCommunityFactory::parish()], FieldPlace::IS_PARISH_CHURCH->value => true]);
        DummyFieldFactory::createOne(['place' => $moving, 'name' => FieldPlace::WIKIDATA_ID->value, 'intVal' => 2001]);
        $joining = DummyPlaceFactory::withValues([FieldPlace::PARENT_COMMUNITIES->value => [DummyCommunityFactory::parish()]]);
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
        $parish = DummyCommunityFactory::parish();
        $parishChurch = DummyPlaceFactory::withValues([FieldPlace::PARENT_COMMUNITIES->value => [$parish], FieldPlace::IS_PARISH_CHURCH->value => true]);
        $place = DummyPlaceFactory::withValues([FieldPlace::PARENT_COMMUNITIES->value => [DummyCommunityFactory::parish()]]);
        $this->em->clear();

        // The place becomes a parish church before it moves to the parish
        self::assertRefused($this->patchPlaceFields($place, $this->agent, [
            self::field(FieldPlace::IS_PARISH_CHURCH, true),
            self::field(FieldPlace::PARENT_COMMUNITIES, [(string) $parish->id]),
        ]), $parishChurch, $parish);
    }

    public function testUnrelatedWritesAreNotCheckedAgainstAnExistingConflict(): void
    {
        $parish = DummyCommunityFactory::parish();
        DummyPlaceFactory::withValues([FieldPlace::PARENT_COMMUNITIES->value => [$parish], FieldPlace::IS_PARISH_CHURCH->value => true]);
        $place = DummyPlaceFactory::withValues([FieldPlace::PARENT_COMMUNITIES->value => [$parish], FieldPlace::IS_PARISH_CHURCH->value => true]);
        $this->em->clear();

        self::assertResponse($this->patchPlaceFields($place, $this->agent, [self::field(FieldPlace::NAME, 'Église Saint-Jean')]));
    }

    public function testOnlyBooleansAreAccepted(): void
    {
        $response = self::assertResponse(
            $this->patchPlaceFields(DummyPlaceFactory::createOne(), $this->agent, [self::field(FieldPlace::IS_PARISH_CHURCH, 'yes')]),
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
