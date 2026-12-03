<?php

declare(strict_types=1);

namespace App\Tests\Admin\Integration;

use App\Admin\Application\AdminFieldInput;
use App\Admin\Application\AdminFieldsWriter;
use App\Admin\Application\FieldsRejectedException;
use App\Admin\Application\PlaceFieldsEditor;
use App\Admin\Domain\Model\AdminUser;
use App\Agent\Domain\Model\Agent;
use App\Field\Domain\Enum\FieldCommunity;
use App\Field\Domain\Enum\FieldEngine;
use App\Field\Domain\Enum\FieldPlace;
use App\Field\Domain\Enum\FieldReliability;
use App\Field\Domain\FieldValueNormalizer;
use App\Field\Domain\Model\Field;
use App\FieldHolder\Community\Domain\Enum\CommunityType;
use App\FieldHolder\Community\Domain\Model\Community;
use App\FieldHolder\Community\Domain\Service\SearchHelperInterface;
use App\FieldHolder\Place\Domain\Enum\PlaceDeletionReason;
use App\FieldHolder\Place\Domain\Enum\PlaceState;
use App\FieldHolder\Place\Domain\Enum\PlaceType;
use App\FieldHolder\Place\Domain\Model\Place;
use App\Shared\Domain\Enum\SearchIndex;
use App\Tests\Admin\DummyFactory\DummyAdminUserFactory;
use App\Tests\Agent\DummyFactory\DummyAgentFactory;
use App\Tests\Field\DummyFactory\DummyFieldFactory;
use App\Tests\FieldHolder\Community\DummyFactory\DummyCommunityFactory;
use App\Tests\FieldHolder\Place\DummyFactory\DummyPlaceFactory;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

final class PlaceFieldsEditorTest extends KernelTestCase
{
    use Factories;

    private PlaceFieldsEditor $editor;

    private EntityManagerInterface $em;

    private Agent $scraper;

    private AdminUser $adminUser;

    private Community $parish;

    private Place $place;

    protected function setUp(): void
    {
        $this->editor = self::getContainer()->get(PlaceFieldsEditor::class);
        $searchHelper = self::getContainer()->get(SearchHelperInterface::class);
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $searchHelper->deleteIndex(SearchIndex::PLACE);
        $searchHelper->createIndex(SearchIndex::PLACE);
        $searchHelper->putMapping(SearchIndex::PLACE);

        $this->scraper = DummyAgentFactory::createOne(['name' => 'scraper']);
        $this->adminUser = DummyAdminUserFactory::createOne();
        $this->parish = DummyCommunityFactory::parish('Paroisse Saint-Jean');
        $this->place = DummyPlaceFactory::scraped($this->scraper, 'Église Saint-Georges', [
            FieldPlace::TYPE->value => PlaceType::CHURCH->value,
            FieldPlace::LATITUDE->value => 45.757,
            FieldPlace::LONGITUDE->value => 4.827,
            FieldPlace::PARENT_COMMUNITIES->value => [$this->parish],
        ]);
    }

    public function testAppliedValuesAreWrittenByTheAdminAgentAndWin(): void
    {
        $changes = $this->editor->apply($this->place, $this->adminUser, [
            new AdminFieldInput(FieldPlace::NAME, 'Église Saint-Georges de Lyon', 'https://saintgeorges.example'),
            new AdminFieldInput(FieldPlace::TYPE, PlaceType::CHAPEL->value),
            new AdminFieldInput(FieldPlace::LATITUDE, 45.7581),
            new AdminFieldInput(FieldPlace::LONGITUDE, 4.8279),
            new AdminFieldInput(FieldPlace::WEBSITE, null),
        ]);

        self::assertSame(4, $changes);
        $place = $this->reload($this->place);
        $name = $place->getMostTrustableFieldByName(FieldPlace::NAME);
        self::assertSame('Église Saint-Georges de Lyon', $name?->getValue());
        self::assertSame(AdminUser::AGENT_NAME, $name->agent->name, 'The value is written on behalf of the agent of the admins');
        self::assertSame(FieldEngine::HUMAN, $name->engine);
        self::assertSame(FieldReliability::HIGH, $name->reliability);
        self::assertSame(AdminFieldsWriter::SOURCE, $name->source);
        self::assertSame('https://saintgeorges.example', $name->explanation);
        self::assertCount(2, $place->getFieldsByName(FieldPlace::NAME), 'The scraper value is kept');
        self::assertSame(['lat' => 45.7581, 'lon' => 4.8279], $place->location());
    }

    public function testUnchangedValuesAreNotWrittenAgain(): void
    {
        $inputs = [new AdminFieldInput(FieldPlace::NAME, 'Église Saint-Georges de Lyon'), new AdminFieldInput(FieldPlace::CITY, null)];
        self::assertSame(1, $this->editor->apply($this->place, $this->adminUser, $inputs));

        self::assertSame(0, $this->editor->apply($this->reload($this->place), $this->adminUser, $inputs));
    }

    public function testNullValueRemovesTheAdminValue(): void
    {
        $this->editor->apply($this->place, $this->adminUser, [new AdminFieldInput(FieldPlace::NAME, 'Église Saint-Georges de Lyon')]);

        self::assertSame(1, $this->editor->apply($this->reload($this->place), $this->adminUser, [new AdminFieldInput(FieldPlace::NAME, null)]));

        $place = $this->reload($this->place);
        self::assertSame('Église Saint-Georges', $place->getMostTrustableFieldByName(FieldPlace::NAME)?->getValue(), 'The scraper value is retained again');
        self::assertCount(1, $place->getFieldsByName(FieldPlace::NAME));
    }

    public function testCreatedPlaceHoldsTheValuesOfTheAdminAgent(): void
    {
        $created = $this->editor->create($this->adminUser, [
            new AdminFieldInput(FieldPlace::NAME, "Chapelle de l'Hôtel-Dieu"),
            new AdminFieldInput(FieldPlace::TYPE, PlaceType::CHAPEL->value),
            new AdminFieldInput(FieldPlace::LATITUDE, 45.7578),
            new AdminFieldInput(FieldPlace::LONGITUDE, 4.836),
            new AdminFieldInput(FieldPlace::PARENT_COMMUNITIES, [(string) $this->parish->id?->toString()]),
            new AdminFieldInput(FieldPlace::WEBSITE, null),
        ]);

        $place = $this->reload($created);
        self::assertEqualsCanonicalizing(
            [FieldPlace::NAME->value, FieldPlace::TYPE->value, FieldPlace::LATITUDE->value, FieldPlace::LONGITUDE->value, FieldPlace::PARENT_COMMUNITIES->value],
            $place->fields->map(static fn (Field $field): string => $field->name)->getValues(),
        );
        foreach ($place->fields as $field) {
            self::assertSame(AdminUser::AGENT_NAME, $field->agent->name);
        }
        self::assertSame([$this->parish->id?->toString()], array_map(static fn (Community $parish): ?string => $parish->id?->toString(), $place->parentCommunities()));
    }

    public function testRejectedCreationIsNotWritten(): void
    {
        $places = $this->placeCount();

        try {
            $this->editor->create($this->adminUser, [
                new AdminFieldInput(FieldPlace::NAME, 'Église Saint-Paul'),
                new AdminFieldInput(FieldPlace::COUNTRY_CODE, 'XX'),
            ]);
            self::fail('The invalid country code is rejected');
        } catch (FieldsRejectedException $e) {
            self::assertSame(["Country code 'XX' is not valid."], $e->errors);
        }

        $this->em->clear();
        self::assertSame($places, $this->placeCount());
    }

    /**
     * @dataProvider invalidParishes
     *
     * @param callable(self): list<string> $ids
     */
    public function testInvalidParishesAreRejected(callable $ids, string $error): void
    {
        try {
            $this->editor->apply($this->place, $this->adminUser, [new AdminFieldInput(FieldPlace::PARENT_COMMUNITIES, $ids($this))]);
            self::fail('The parishes are rejected');
        } catch (FieldsRejectedException $e) {
            self::assertSame([$error], $e->errors);
        }

        self::assertNull($this->reload($this->place)->getFieldByNameAndAgent(FieldPlace::PARENT_COMMUNITIES, $this->adminUser->agent));
    }

    /**
     * @return iterable<string, array{callable(self): list<string>, string}>
     */
    public static function invalidParishes(): iterable
    {
        yield 'a diocese' => [
            static fn (): array => [(string) DummyCommunityFactory::createOne(['fields' => [
                DummyFieldFactory::createOne(['name' => FieldCommunity::TYPE->value, 'stringVal' => CommunityType::DIOCESE->value]),
                DummyFieldFactory::createOne(['name' => FieldCommunity::NAME->value, 'stringVal' => 'Diocèse de Lyon']),
            ]])->id?->toString()],
            "« Paroisses » : « Diocèse de Lyon » n'est pas une paroisse.",
        ];
        yield 'an unknown community' => [
            static fn (self $test): array => [(string) $test->parish->id?->toString(), Uuid::v7()->toString()],
            '« Paroisses » : paroisse introuvable.',
        ];
    }

    /**
     * @dataProvider invalidPositions
     *
     * @param list<AdminFieldInput> $inputs
     * @param list<string>          $errors
     */
    public function testInvalidPositionsAreRejected(array $inputs, array $errors): void
    {
        try {
            $this->editor->apply($this->place, $this->adminUser, $inputs);
            self::fail('The position is rejected');
        } catch (FieldsRejectedException $e) {
            self::assertSame($errors, $e->errors);
        }

        self::assertSame(['lat' => 45.757, 'lon' => 4.827], $this->reload($this->place)->location());
    }

    /**
     * @return iterable<string, array{list<AdminFieldInput>, list<string>}>
     */
    public static function invalidPositions(): iterable
    {
        $together = '« Latitude » et « Longitude » : les deux coordonnées vont ensemble.';

        yield 'a latitude alone' => [[new AdminFieldInput(FieldPlace::LATITUDE, 45.76)], [$together]];
        yield 'a longitude alone' => [[new AdminFieldInput(FieldPlace::LATITUDE, null), new AdminFieldInput(FieldPlace::LONGITUDE, 4.83)], [$together]];
        yield 'a latitude beyond the pole' => [
            [new AdminFieldInput(FieldPlace::LATITUDE, 90.5), new AdminFieldInput(FieldPlace::LONGITUDE, 4.83)],
            ['« Latitude » : un nombre de degrés entre -90 et 90 est attendu.'],
        ];
        yield 'a longitude beyond the antimeridian' => [
            [new AdminFieldInput(FieldPlace::LATITUDE, 45.76), new AdminFieldInput(FieldPlace::LONGITUDE, -180.5)],
            ['« Longitude » : un nombre de degrés entre -180 et 180 est attendu.'],
        ];
        yield 'an integer' => [
            [new AdminFieldInput(FieldPlace::LATITUDE, 45), new AdminFieldInput(FieldPlace::LONGITUDE, 4.83)],
            ['« Latitude » : un nombre de degrés entre -90 et 90 est attendu.'],
        ];
    }

    /**
     * @dataProvider validPositions
     */
    public function testValidPositionsAreWritten(float $latitude, float $longitude): void
    {
        $this->editor->apply($this->place, $this->adminUser, [new AdminFieldInput(FieldPlace::LATITUDE, $latitude), new AdminFieldInput(FieldPlace::LONGITUDE, $longitude)]);

        self::assertSame(['lat' => $latitude, 'lon' => $longitude], $this->reload($this->place)->location());
    }

    /**
     * @return iterable<string, array{float, float}>
     */
    public static function validPositions(): iterable
    {
        yield 'zero, which is no missing value' => [0.0, 0.0];
        yield 'negative' => [-33.8568, -151.2153];
        yield 'the bounds' => [-90.0, 180.0];
    }

    public function testACoordinateCanOnlyBeRemovedWithTheOther(): void
    {
        $this->editor->apply($this->place, $this->adminUser, [new AdminFieldInput(FieldPlace::LATITUDE, 45.76), new AdminFieldInput(FieldPlace::LONGITUDE, 4.83)]);

        try {
            $this->editor->apply($this->reload($this->place), $this->adminUser, [new AdminFieldInput(FieldPlace::LATITUDE, null)]);
            self::fail('The admin longitude would be left alone');
        } catch (FieldsRejectedException $e) {
            self::assertSame(['« Latitude » et « Longitude » : les deux coordonnées vont ensemble.'], $e->errors);
        }

        $changes = $this->editor->apply($this->reload($this->place), $this->adminUser, [new AdminFieldInput(FieldPlace::LATITUDE, null), new AdminFieldInput(FieldPlace::LONGITUDE, null)]);
        self::assertSame(2, $changes);
        self::assertSame(['lat' => 45.757, 'lon' => 4.827], $this->reload($this->place)->location(), 'The position of the scraper is retained again');
    }

    /**
     * Removing an admin value can make another agent's retained, and the place a second parish church.
     */
    public function testRemovingAnAdminValueCannotMakeASecondParishChurch(): void
    {
        // The scraper makes the cathedral the parish church: the admins withdraw it, then designate Saint-Georges
        $cathedral = DummyPlaceFactory::scraped($this->scraper, 'Cathédrale Saint-Jean', [
            FieldPlace::PARENT_COMMUNITIES->value => [$this->parish],
            FieldPlace::IS_PARISH_CHURCH->value => true,
        ]);
        $this->editor->apply($this->reload($cathedral), $this->adminUser, [new AdminFieldInput(FieldPlace::IS_PARISH_CHURCH, false)]);
        $this->editor->apply($this->reload($this->place), $this->adminUser, [new AdminFieldInput(FieldPlace::IS_PARISH_CHURCH, true)]);

        try {
            $this->editor->apply($this->reload($cathedral), $this->adminUser, [new AdminFieldInput(FieldPlace::IS_PARISH_CHURCH, null)]);
            self::fail('The value of the scraper would make the cathedral a second parish church');
        } catch (FieldsRejectedException $e) {
            self::assertStringContainsString('is already the parish church', implode(' ', $e->errors));
        }

        self::assertFalse($this->adminValue($this->reload($cathedral), FieldPlace::IS_PARISH_CHURCH), 'The admin value is kept');
    }

    public function testExplanationAloneIsRejected(): void
    {
        $this->expectException(FieldsRejectedException::class);
        $this->expectExceptionMessage("« Ville » : une explication ne peut accompagner qu'une valeur.");

        $this->editor->apply($this->place, $this->adminUser, [new AdminFieldInput(FieldPlace::CITY, null, 'Annuaire diocésain')]);
    }

    public function testReadOnlyFieldsCannotBeEdited(): void
    {
        $this->expectException(LogicException::class);

        $this->editor->apply($this->place, $this->adminUser, [new AdminFieldInput(FieldPlace::STATE, 'deleted')]);
    }

    public function testCommunityFieldsCannotBeEdited(): void
    {
        $this->expectException(LogicException::class);

        $this->editor->apply($this->place, $this->adminUser, [new AdminFieldInput(FieldCommunity::CONTACT_CITY, 'Lyon')]);
    }

    public function testADeletedPlaceKeepsItsValues(): void
    {
        $this->editor->apply($this->place, $this->adminUser, [new AdminFieldInput(FieldPlace::CITY, 'Lyon')]);

        $this->editor->delete($this->reload($this->place), $this->adminUser, PlaceDeletionReason::DESECRATED, 'Arrêté de désaffectation');

        $place = $this->reload($this->place);
        self::assertTrue($place->isDeleted());
        $state = $place->getFieldByNameAndAgent(FieldPlace::STATE, $this->adminUser->agent);
        self::assertSame(PlaceState::DELETED->value, $state?->getValue());
        self::assertSame(FieldEngine::HUMAN, $state->engine);
        self::assertSame(FieldReliability::HIGH, $state->reliability);
        $reason = $place->getFieldByNameAndAgent(FieldPlace::DELETION_REASON, $this->adminUser->agent);
        self::assertSame(PlaceDeletionReason::DESECRATED->value, $reason?->getValue());
        self::assertSame('Arrêté de désaffectation', $reason->explanation);
        self::assertSame('Lyon', $this->adminValue($place, FieldPlace::CITY), 'The other values are kept');
        self::assertSame(['lat' => 45.757, 'lon' => 4.827], $place->location());
    }

    public function testADeletedPlaceCannotBeDeletedAgain(): void
    {
        $place = DummyPlaceFactory::scraped($this->scraper, 'Chapelle détruite', [
            FieldPlace::STATE->value => PlaceState::DELETED->value,
            FieldPlace::DELETION_REASON->value => PlaceDeletionReason::DESTROYED->value,
        ]);

        try {
            $this->editor->delete($place, $this->adminUser, PlaceDeletionReason::DUPLICATE, null);
            self::fail('The place is already deleted');
        } catch (FieldsRejectedException $e) {
            self::assertSame(['Ce lieu est déjà supprimé.'], $e->errors);
        }

        self::assertNull($this->reload($place)->getFieldByNameAndAgent(FieldPlace::STATE, $this->adminUser->agent));
    }

    /**
     * The admin agent already deletes the place, but another agent's more recent value is retained: a deletion, even
     * with another reason, wouldn't delete it.
     *
     * @dataProvider reasons
     */
    public function testADeletionWhichLeavesThePlaceActiveIsRejected(PlaceDeletionReason $reason): void
    {
        $otherHuman = DummyAgentFactory::createOne(['name' => 'diocèse']);
        $humanField = static fn (Agent $agent, FieldPlace $name, string $value, string $date): Field => DummyFieldFactory::createOne([
            'name' => $name->value,
            'stringVal' => $value,
            'agent' => $agent,
            'engine' => FieldEngine::HUMAN,
            'reliability' => FieldReliability::HIGH,
            'createdAt' => new DateTimeImmutable($date),
        ]);
        $place = DummyPlaceFactory::createOne(['fields' => [
            $humanField($this->adminUser->agent, FieldPlace::STATE, PlaceState::DELETED->value, '2025-01-01'),
            $humanField($this->adminUser->agent, FieldPlace::DELETION_REASON, PlaceDeletionReason::GARBAGE->value, '2025-01-01'),
            $humanField($otherHuman, FieldPlace::STATE, PlaceState::ACTIVE->value, '2026-01-01'),
        ]]);
        self::assertFalse($place->isDeleted());

        try {
            $this->editor->delete($place, $this->adminUser, $reason, null);
            self::fail('The place stays active');
        } catch (FieldsRejectedException $e) {
            self::assertSame(['La suppression admin existe déjà, mais un autre agent donne ce lieu comme actif, plus récemment.'], $e->errors);
        }

        self::assertSame(PlaceDeletionReason::GARBAGE->value, $this->adminValue($this->reload($place), FieldPlace::DELETION_REASON), 'Nothing is written');
    }

    /**
     * @return iterable<string, array{PlaceDeletionReason}>
     */
    public static function reasons(): iterable
    {
        yield 'the same reason' => [PlaceDeletionReason::GARBAGE];
        yield 'another reason' => [PlaceDeletionReason::DUPLICATE];
    }

    private function adminValue(Place $place, FieldPlace $name): mixed
    {
        return FieldValueNormalizer::normalize($place->getFieldByNameAndAgent($name, $this->adminUser->agent)?->getValue());
    }

    private function reload(Place $place): Place
    {
        $this->em->clear();
        // Detached by the clear: the editor writes on behalf of its agent
        $adminUser = $this->em->find(AdminUser::class, $this->adminUser->id);
        self::assertInstanceOf(AdminUser::class, $adminUser);
        $this->adminUser = $adminUser;
        $scraper = $this->em->find(Agent::class, $this->scraper->id);
        self::assertInstanceOf(Agent::class, $scraper);
        $this->scraper = $scraper;
        $reloaded = $this->em->find(Place::class, $place->id);
        self::assertInstanceOf(Place::class, $reloaded);

        return $reloaded;
    }

    private function placeCount(): int
    {
        return $this->em->getRepository(Place::class)->count();
    }
}
