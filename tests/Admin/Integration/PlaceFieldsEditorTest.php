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
use App\FieldHolder\Community\Domain\Enum\CommunityState;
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
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

final class PlaceFieldsEditorTest extends KernelTestCase
{
    use Factories;

    private PlaceFieldsEditor $editor;

    private SearchHelperInterface $searchHelper;

    private EntityManagerInterface $em;

    private Agent $scraper;

    private AdminUser $adminUser;

    /** Public: read by the data providers */
    public Community $parish;

    private Place $place;

    protected function setUp(): void
    {
        $this->editor = self::getContainer()->get(PlaceFieldsEditor::class);
        $this->searchHelper = self::getContainer()->get(SearchHelperInterface::class);
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->searchHelper->deleteIndex(SearchIndex::PLACE);
        $this->searchHelper->ensureIndex(SearchIndex::PLACE);

        $this->scraper = DummyAgentFactory::createOne(['name' => 'scraper']);
        $this->adminUser = DummyAdminUserFactory::createOne();
        $this->parish = $this->community(CommunityType::PARISH, 'Paroisse Saint-Jean');
        $this->place = $this->place('Église Saint-Georges', [
            FieldPlace::TYPE->value => PlaceType::CHURCH->value,
            FieldPlace::LATITUDE->value => 45.757,
            FieldPlace::LONGITUDE->value => 4.827,
            FieldPlace::PARENT_COMMUNITIES->value => new ArrayCollection([$this->parish]),
        ]);
    }

    public function testAppliedValuesAreWrittenByTheAdminAgentWinAndAreIndexed(): void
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

        $document = $this->placeDocument($place, $this->parish);
        self::assertSame('Église Saint-Georges de Lyon', $document['name']);
        self::assertSame(PlaceType::CHAPEL->value, $document['type']);
        self::assertSame(['lat' => 45.7581, 'lon' => 4.8279], $document['location']);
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

    public function testCreatedPlaceHoldsTheValuesOfTheAdminAgentAndIsIndexed(): void
    {
        $created = $this->editor->create($this->adminUser, [
            new AdminFieldInput(FieldPlace::NAME, "Chapelle de l'Hôtel-Dieu"),
            new AdminFieldInput(FieldPlace::TYPE, PlaceType::CHAPEL->value),
            new AdminFieldInput(FieldPlace::IS_PARISH_CHURCH, false),
            new AdminFieldInput(FieldPlace::LATITUDE, 45.7578),
            new AdminFieldInput(FieldPlace::LONGITUDE, 4.836),
            new AdminFieldInput(FieldPlace::PARENT_COMMUNITIES, [(string) $this->parish->id?->toString()]),
            new AdminFieldInput(FieldPlace::WEBSITE, null),
        ]);

        $place = $this->reload($created);
        self::assertEqualsCanonicalizing(
            [FieldPlace::NAME->value, FieldPlace::TYPE->value, FieldPlace::LATITUDE->value, FieldPlace::LONGITUDE->value, FieldPlace::PARENT_COMMUNITIES->value],
            $place->fields->map(static fn (Field $field): string => $field->name)->getValues(),
            'An unchecked parish church box gives no value',
        );
        foreach ($place->fields as $field) {
            self::assertSame(AdminUser::AGENT_NAME, $field->agent->name);
        }
        self::assertSame([$this->parish->id?->toString()], array_map(static fn (Community $parish): ?string => $parish->id?->toString(), $place->parentCommunities()));

        $document = $this->placeDocument($place, $this->parish);
        self::assertSame("Chapelle de l'Hôtel-Dieu", $document['name']);
        self::assertSame(['lat' => 45.7578, 'lon' => 4.836], $document['location']);
    }

    public function testCreatedPlaceRequiresAName(): void
    {
        $this->expectException(FieldsRejectedException::class);
        $this->expectExceptionMessage('« Nom » : obligatoire pour créer un lieu.');

        $this->editor->create($this->adminUser, [new AdminFieldInput(FieldPlace::NAME, '  '), new AdminFieldInput(FieldPlace::CITY, 'Lyon')]);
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
            static fn (self $test): array => [(string) $test->community(CommunityType::DIOCESE, 'Diocèse de Lyon')->id?->toString()],
            "« Paroisses » : « Diocèse de Lyon » n'est pas une paroisse.",
        ];
        yield 'an unknown community' => [
            static fn (self $test): array => [(string) $test->parish->id?->toString(), Uuid::v7()->toString()],
            '« Paroisses » : paroisse introuvable.',
        ];
        yield 'a deleted parish' => [
            static fn (self $test): array => [(string) $test->community(CommunityType::PARISH, 'Paroisse dissoute', CommunityState::DELETED)->id?->toString()],
            '« Paroisses » : « Paroisse dissoute » est supprimée.',
        ];
    }

    /**
     * Deleting a parish doesn't prevent editing its places: only adding it is rejected.
     */
    public function testAParishDeletedSinceItWasGivenDoesNotBlockTheEdits(): void
    {
        $parish = $this->community(CommunityType::PARISH, 'Paroisse bientôt dissoute');
        $parishIds = [(string) $parish->id?->toString()];
        $this->editor->apply($this->place, $this->adminUser, [new AdminFieldInput(FieldPlace::PARENT_COMMUNITIES, $parishIds)]);
        $parish->fields->add(DummyFieldFactory::createOne([
            'name' => FieldCommunity::STATE->value,
            'stringVal' => CommunityState::DELETED->value,
            'agent' => $this->scraper,
            'engine' => FieldEngine::SCRAPER,
            'reliability' => FieldReliability::HIGH,
            'community' => $parish,
        ]));

        $changes = $this->editor->apply($this->reload($this->place), $this->adminUser, [
            new AdminFieldInput(FieldPlace::PARENT_COMMUNITIES, $parishIds),
            new AdminFieldInput(FieldPlace::CITY, 'Lyon'),
        ]);

        self::assertSame(1, $changes);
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
     * The checkbox shows the retained value: submitting it as is gives no admin value.
     */
    public function testTheParishChurchBoxGivesAValueOnlyWhenChanged(): void
    {
        $place = $this->parishChurch('Cathédrale Saint-Jean', $this->scraper);

        self::assertSame(0, $this->editor->apply($place, $this->adminUser, [new AdminFieldInput(FieldPlace::IS_PARISH_CHURCH, true)]));
        self::assertNull($this->adminValue($this->reload($place), FieldPlace::IS_PARISH_CHURCH));

        self::assertSame(1, $this->editor->apply($this->reload($place), $this->adminUser, [new AdminFieldInput(FieldPlace::IS_PARISH_CHURCH, false)]));
        $place = $this->reload($place);
        self::assertFalse($this->adminValue($place, FieldPlace::IS_PARISH_CHURCH));
        self::assertFalse($place->isParishChurch());

        // Once the admin agent has a value, the box writes it
        self::assertSame(1, $this->editor->apply($place, $this->adminUser, [new AdminFieldInput(FieldPlace::IS_PARISH_CHURCH, true)]));
        self::assertTrue($this->adminValue($this->reload($place), FieldPlace::IS_PARISH_CHURCH));
    }

    public function testAnExplanationConfirmsTheRetainedParishChurch(): void
    {
        $place = $this->parishChurch('Cathédrale Saint-Jean', $this->scraper);

        self::assertSame(1, $this->editor->apply($place, $this->adminUser, [new AdminFieldInput(FieldPlace::IS_PARISH_CHURCH, true, 'Annuaire diocésain')]));

        self::assertTrue($this->adminValue($this->reload($place), FieldPlace::IS_PARISH_CHURCH));
    }

    public function testASecondParishChurchIsRejectedWithTheNamesOfTheFirstOne(): void
    {
        $this->parishChurch('Cathédrale Saint-Jean', $this->scraper);

        try {
            $this->editor->apply($this->reload($this->place), $this->adminUser, [
                new AdminFieldInput(FieldPlace::IS_PARISH_CHURCH, true),
                new AdminFieldInput(FieldPlace::CITY, 'Lyon'),
            ]);
            self::fail('A parish has a single parish church');
        } catch (FieldsRejectedException $e) {
            self::assertSame(["« Église paroissiale » : « Cathédrale Saint-Jean » est déjà l'église paroissiale de « Paroisse Saint-Jean ». Décochez-la d'abord."], $e->errors);
        }

        $place = $this->reload($this->place);
        self::assertNull($this->adminValue($place, FieldPlace::IS_PARISH_CHURCH), 'Nothing is written');
        self::assertNull($this->adminValue($place, FieldPlace::CITY));
    }

    public function testASecondParishChurchIsRejectedAtTheCreation(): void
    {
        $this->parishChurch('Cathédrale Saint-Jean', $this->scraper);
        $places = $this->placeCount();

        try {
            $this->editor->create($this->adminUser, [
                new AdminFieldInput(FieldPlace::NAME, 'Église Saint-Paul'),
                new AdminFieldInput(FieldPlace::IS_PARISH_CHURCH, true),
                new AdminFieldInput(FieldPlace::PARENT_COMMUNITIES, [(string) $this->parish->id?->toString()]),
            ]);
            self::fail('A parish has a single parish church');
        } catch (FieldsRejectedException $e) {
            self::assertSame(["« Église paroissiale » : « Cathédrale Saint-Jean » est déjà l'église paroissiale de « Paroisse Saint-Jean ». Décochez-la d'abord."], $e->errors);
        }

        $this->em->clear();
        self::assertSame($places, $this->placeCount());
    }

    /**
     * FieldService only checks the values it writes: removing an admin value can make another agent's retained, and
     * the place a second parish church.
     */
    public function testRemovingAnAdminValueCannotMakeASecondParishChurch(): void
    {
        // The scraper makes the cathedral the parish church: the admins withdraw it, then designate Saint-Georges
        $cathedral = $this->parishChurch('Cathédrale Saint-Jean', $this->scraper);
        $this->editor->apply($cathedral, $this->adminUser, [new AdminFieldInput(FieldPlace::IS_PARISH_CHURCH, false)]);
        $this->editor->apply($this->reload($this->place), $this->adminUser, [new AdminFieldInput(FieldPlace::IS_PARISH_CHURCH, true)]);

        try {
            $this->editor->apply($this->reload($cathedral), $this->adminUser, [new AdminFieldInput(FieldPlace::IS_PARISH_CHURCH, null)]);
            self::fail('The value of the scraper would make the cathedral a second parish church');
        } catch (FieldsRejectedException $e) {
            self::assertSame(["« Église paroissiale » : « Église Saint-Georges » est déjà l'église paroissiale de « Paroisse Saint-Jean ». Décochez-la d'abord."], $e->errors);
        }

        self::assertFalse($this->adminValue($this->reload($cathedral), FieldPlace::IS_PARISH_CHURCH), 'The admin value is kept');
    }

    public function testRemovingTheAdminParishesCannotMakeASecondParishChurch(): void
    {
        $this->editor->apply($this->place, $this->adminUser, [new AdminFieldInput(FieldPlace::IS_PARISH_CHURCH, true)]);
        // Of Saint-Jean according to the scraper, the admins moved the cathedral to another parish, as its parish church
        $cathedral = $this->place('Cathédrale Saint-Jean', [FieldPlace::PARENT_COMMUNITIES->value => new ArrayCollection([$this->parish])]);
        $otherParish = $this->community(CommunityType::PARISH, 'Paroisse Saint-Nizier');
        $this->editor->apply($this->reload($cathedral), $this->adminUser, [
            new AdminFieldInput(FieldPlace::PARENT_COMMUNITIES, [(string) $otherParish->id?->toString()]),
            new AdminFieldInput(FieldPlace::IS_PARISH_CHURCH, true),
        ]);

        try {
            $this->editor->apply($this->reload($cathedral), $this->adminUser, [new AdminFieldInput(FieldPlace::PARENT_COMMUNITIES, null)]);
            self::fail('Back in Saint-Jean, the cathedral would be its second parish church');
        } catch (FieldsRejectedException $e) {
            self::assertSame(["« Église paroissiale » : « Église Saint-Georges » est déjà l'église paroissiale de « Paroisse Saint-Jean ». Décochez-la d'abord."], $e->errors);
        }

        self::assertSame([(string) $otherParish->id?->toString()], $this->adminValue($this->reload($cathedral), FieldPlace::PARENT_COMMUNITIES), 'The admin value is kept');
    }

    /**
     * A conflict the place already has, in another parish, doesn't hide a new one: only the new one is reported.
     */
    public function testAnExistingConflictDoesNotHideANewOne(): void
    {
        $otherParish = $this->community(CommunityType::PARISH, 'Paroisse Saint-Nizier');
        $parishChurch = static fn (array $parishes): array => [
            FieldPlace::IS_PARISH_CHURCH->value => true,
            FieldPlace::PARENT_COMMUNITIES->value => new ArrayCollection($parishes),
        ];
        $this->place('Cathédrale Saint-Jean', $parishChurch([$this->parish]));
        $this->place('Église Saint-Nizier', $parishChurch([$otherParish]));
        // The scraper makes the basilica a second parish church of both parishes. The admins only kept Saint-Jean
        // before the cathedral became its parish church: FieldService would now reject a write of these fields.
        $basilica = $this->place('Basilique', $parishChurch([$this->parish, $otherParish]));
        DummyFieldFactory::createOne([
            'name' => FieldPlace::PARENT_COMMUNITIES->value,
            'communitiesVal' => new ArrayCollection([$this->parish]),
            'agent' => $this->adminUser->agent,
            'engine' => FieldEngine::HUMAN,
            'reliability' => FieldReliability::HIGH,
            'place' => $basilica,
        ]);
        $basilica = $this->reload($basilica);
        self::assertCount(1, $basilica->parishChurchConflicts(), 'Only the conflict in Saint-Jean exists');

        try {
            $this->editor->apply($basilica, $this->adminUser, [new AdminFieldInput(FieldPlace::PARENT_COMMUNITIES, null)]);
            self::fail('Back in Saint-Nizier, the basilica would be its second parish church');
        } catch (FieldsRejectedException $e) {
            self::assertSame(["« Église paroissiale » : « Église Saint-Nizier » est déjà l'église paroissiale de « Paroisse Saint-Nizier ». Décochez-la d'abord."], $e->errors);
        }
    }

    /**
     * The message of the parish church doesn't hide the other violations: here, the write stops at the first one.
     */
    public function testOtherViolationsAreReportedAsTheyAre(): void
    {
        $this->parishChurch('Cathédrale Saint-Jean', $this->scraper);

        try {
            $this->editor->apply($this->reload($this->place), $this->adminUser, [
                new AdminFieldInput(FieldPlace::IS_PARISH_CHURCH, true),
                new AdminFieldInput(FieldPlace::WEBSITE, 'https://saintgeorges.example/'.str_repeat('a', 255)),
            ]);
            self::fail('The website is too long');
        } catch (FieldsRejectedException $e) {
            self::assertSame(['Field website cannot be longer than 255 characters'], $e->errors);
        }
    }

    public function testAParishChurchBelongsToAParish(): void
    {
        $place = $this->place('Chapelle isolée', []);

        try {
            $this->editor->apply($place, $this->adminUser, [new AdminFieldInput(FieldPlace::IS_PARISH_CHURCH, true)]);
            self::fail('A parish church without parish is rejected');
        } catch (FieldsRejectedException $e) {
            self::assertSame(["« Église paroissiale » : le lieu n'est rattaché à aucune paroisse."], $e->errors);
        }

        $changes = $this->editor->apply($this->reload($place), $this->adminUser, [
            new AdminFieldInput(FieldPlace::IS_PARISH_CHURCH, true),
            new AdminFieldInput(FieldPlace::PARENT_COMMUNITIES, [(string) $this->parish->id?->toString()]),
        ]);
        self::assertSame(2, $changes, 'Along with its parish, it is accepted');
    }

    /**
     * Only a change is checked: a parish church which already belongs to no parish doesn't block unrelated edits.
     */
    public function testAnExistingParishChurchWithoutParishDoesNotBlockTheEdits(): void
    {
        $place = $this->parishChurch('Ancienne église paroissiale', $this->scraper, []);

        self::assertSame(1, $this->editor->apply($place, $this->adminUser, [new AdminFieldInput(FieldPlace::CITY, 'Lyon')]));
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

    public function testADeletedPlaceLeavesTheIndexAndKeepsItsValues(): void
    {
        $this->editor->apply($this->place, $this->adminUser, [new AdminFieldInput(FieldPlace::CITY, 'Lyon')]);
        $this->placeDocument($this->place, $this->parish);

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

        $this->searchHelper->refresh(SearchIndex::PLACE);
        self::assertNull($this->searchHelper->getDocument(SearchIndex::PLACE, "{$place->id}_{$this->parish->id}"));
    }

    public function testADeletedPlaceCannotBeDeletedAgain(): void
    {
        $place = $this->place('Chapelle détruite', [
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

    public function testARestoredPlaceIsIndexedAgain(): void
    {
        $this->editor->delete($this->place, $this->adminUser, PlaceDeletionReason::GARBAGE, null);

        $this->editor->restore($this->reload($this->place), $this->adminUser);

        $place = $this->reload($this->place);
        self::assertFalse($place->isDeleted());
        self::assertNull($place->getFieldByNameAndAgent(FieldPlace::STATE, $this->adminUser->agent));
        self::assertNull($place->getFieldByNameAndAgent(FieldPlace::DELETION_REASON, $this->adminUser->agent));
        self::assertSame('Église Saint-Georges', $this->placeDocument($place, $this->parish)['name']);
    }

    /**
     * The admin agent already deletes the place, but a more recent human value of another agent is retained: deleting
     * again would change nothing, which is not reported as a success.
     */
    public function testADeletionWhichChangesNothingIsRejected(): void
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
            $this->editor->delete($place, $this->adminUser, PlaceDeletionReason::GARBAGE, null);
            self::fail('The deletion changes nothing');
        } catch (FieldsRejectedException $e) {
            self::assertSame(['La suppression admin existe déjà, mais un autre agent donne ce lieu comme actif, plus récemment.'], $e->errors);
        }
    }

    /**
     * Restoring withdraws the deletion of the admin agent: not the one of another agent.
     */
    public function testOnlyTheDeletionOfTheAdminsIsWithdrawn(): void
    {
        $place = $this->place('Chapelle détruite', [
            FieldPlace::STATE->value => PlaceState::DELETED->value,
            FieldPlace::DELETION_REASON->value => PlaceDeletionReason::DESTROYED->value,
        ]);

        try {
            $this->editor->restore($place, $this->adminUser);
            self::fail('The admin agent did not delete the place');
        } catch (FieldsRejectedException $e) {
            self::assertSame(["Ce lieu n'a pas été supprimé depuis l'admin."], $e->errors);
        }
        self::assertFalse($this->reload($place)->isDeletedBy($this->adminUser->agent));
    }

    public function testRestoringASecondParishChurchIsRejected(): void
    {
        // The cathedral was the parish church: once deleted, Saint-Georges took its place
        $cathedral = $this->parishChurch('Cathédrale Saint-Jean', $this->scraper);
        $this->editor->delete($cathedral, $this->adminUser, PlaceDeletionReason::DUPLICATE, null);
        $this->editor->apply($this->reload($this->place), $this->adminUser, [new AdminFieldInput(FieldPlace::IS_PARISH_CHURCH, true)]);

        try {
            $this->editor->restore($this->reload($cathedral), $this->adminUser);
            self::fail('The cathedral would be a second parish church');
        } catch (FieldsRejectedException $e) {
            self::assertSame([
                "« Église paroissiale » : « Église Saint-Georges » est déjà l'église paroissiale de « Paroisse Saint-Jean ». Décochez-la d'abord.",
                'Ou décochez « Église paroissiale » sur ce lieu avant de le restaurer.',
            ], $e->errors);
        }

        self::assertTrue($this->reload($cathedral)->isDeleted(), 'It stays deleted');
    }

    public function community(CommunityType $type, string $name, ?CommunityState $state = null): Community
    {
        $fields = [$this->scraperField(FieldCommunity::TYPE, $type->value), $this->scraperField(FieldCommunity::NAME, $name)];
        if ($state instanceof CommunityState) {
            $fields[] = $this->scraperField(FieldCommunity::STATE, $state->value);
        }

        return DummyCommunityFactory::createOne(['fields' => $fields]);
    }

    /**
     * A parish church given by $agent, in the parishes (Saint-Jean by default).
     *
     * @param list<Community>|null $parishes
     */
    private function parishChurch(string $name, Agent $agent, ?array $parishes = null): Place
    {
        $place = $this->place($name, [FieldPlace::PARENT_COMMUNITIES->value => new ArrayCollection($parishes ?? [$this->parish])]);
        $place->fields->add(DummyFieldFactory::createOne([
            'name' => FieldPlace::IS_PARISH_CHURCH->value,
            'boolVal' => true,
            'agent' => $agent,
            'engine' => FieldEngine::SCRAPER,
            'reliability' => FieldReliability::HIGH,
            'place' => $place,
        ]));

        return $this->reload($place);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function place(string $name, array $values): Place
    {
        $fields = [$this->scraperField(FieldPlace::NAME, $name)];
        foreach ($values as $fieldName => $value) {
            $fields[] = $this->scraperField(FieldPlace::from($fieldName), $value);
        }

        return DummyPlaceFactory::createOne(['fields' => $fields]);
    }

    private function scraperField(FieldCommunity|FieldPlace $name, mixed $value): Field
    {
        return DummyFieldFactory::createOne([
            'name' => $name->value,
            Field::getPropertyName($name) => $value,
            'agent' => $this->scraper,
            'engine' => FieldEngine::SCRAPER,
            'reliability' => FieldReliability::HIGH,
        ]);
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

    /**
     * @return array<string, mixed>
     */
    private function placeDocument(Place $place, Community $parish): array
    {
        $this->searchHelper->refresh(SearchIndex::PLACE);
        $document = $this->searchHelper->getDocument(SearchIndex::PLACE, "{$place->id}_{$parish->id}");
        self::assertIsArray($document);
        self::assertIsArray($document['_source']);

        return $document['_source'];
    }
}
