<?php

declare(strict_types=1);

namespace App\Tests\Admin\Acceptance;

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
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

/**
 * The creation and the edition of places. The communes come from tests/Admin/Fixtures/communes.json: Lyon (69123) is
 * centered on 45.758, 4.8351.
 */
final class AdminPlaceEditTest extends WebTestCase
{
    use Factories;

    private const string LYON = '69123';

    private KernelBrowser $client;

    private Agent $scraper;

    private AdminUser $adminUser;

    private Community $parish;

    private Place $place;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $searchHelper = self::getContainer()->get(SearchHelperInterface::class);
        $searchHelper->deleteIndex(SearchIndex::PLACE);
        $searchHelper->ensureIndex(SearchIndex::PLACE);

        $this->scraper = DummyAgentFactory::createOne(['name' => 'scraper']);
        $this->adminUser = DummyAdminUserFactory::createOne(['email' => 'admin@openchurch.test']);
        $this->parish = DummyCommunityFactory::createOne(['fields' => [
            $this->scraperField(FieldCommunity::TYPE, CommunityType::PARISH->value),
            $this->scraperField(FieldCommunity::NAME, 'Paroisse Saint-Jean'),
        ]]);
        $this->place = $this->place('Église Saint-Georges', [
            FieldPlace::TYPE->value => PlaceType::CHURCH->value,
            FieldPlace::LATITUDE->value => 45.757,
            FieldPlace::LONGITUDE->value => 4.827,
            FieldPlace::PARENT_COMMUNITIES->value => new ArrayCollection([$this->parish]),
            FieldPlace::WIKIDATA_ID->value => 1234,
        ]);
    }

    public function testThePagesRequireAnAdmin(): void
    {
        $places = $this->placeCount();

        $this->client->request('GET', '/admin/places/new');
        self::assertResponseRedirects('http://localhost/admin/login');
        $this->client->request('GET', "/admin/places/{$this->place->id}/edit");
        self::assertResponseRedirects('http://localhost/admin/login');
        $this->client->request('POST', '/admin/places/new', server: ['HTTP_AUTHORIZATION' => "Bearer {$this->scraper->apiKey}"]);
        self::assertResponseRedirects('http://localhost/admin/login');
        $this->client->request('POST', "/admin/places/{$this->place->id}/fields/name/reset");
        self::assertResponseRedirects('http://localhost/admin/login');

        self::assertSame($places, $this->placeCount());
    }

    /**
     * The search leads to the edition, which leads back to the same search.
     */
    public function testTheSearchIsKeptWhileEditing(): void
    {
        $this->client->loginUser($this->adminUser, 'admin');
        $crawler = $this->client->request('GET', '/admin/places', ['commune' => self::LYON, 'radius' => '5']);

        $editLink = $crawler->filter("tr.place[data-place-id='{$this->place->id}'] a.action-edit");
        self::assertSame("/admin/places/{$this->place->id}/edit?commune=69123&radius=5", $editLink->attr('href'));

        $crawler = $this->client->click($editLink->link());
        self::assertResponseIsSuccessful();
        self::assertSame('/admin/places?commune=69123&radius=5', $crawler->selectLink('Retour à la liste')->attr('href'));

        $this->client->submit($crawler->filter('#place-fields-form')->form(['place_fields[city][value]' => 'Lyon']));
        self::assertResponseRedirects("/admin/places/{$this->place->id}/edit?commune=69123&radius=5");
    }

    public function testEdit(): void
    {
        $this->client->loginUser($this->adminUser, 'admin');
        $editUrl = "/admin/places/{$this->place->id}/edit";
        $crawler = $this->client->request('GET', $editUrl);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Église Saint-Georges');
        self::assertSelectorTextContains('h1 .place-type', 'Église');
        self::assertSame(
            'https://www.openstreetmap.org/?mlat=45.757&mlon=4.827#map=18/45.757/4.827',
            $crawler->filter('a.openstreetmap')->attr('href'),
            'The retained position',
        );
        self::assertSelectorTextContains('tr[data-field="parentCommunities"]', 'Paroisse Saint-Jean');
        foreach (['wikidataId', 'state', 'deletionReason', 'replaces', 'messesInfoId'] as $readOnly) {
            self::assertSelectorTextContains("tr[data-field=\"{$readOnly}\"]", 'Lecture seule');
            self::assertSelectorNotExists("[name=\"place_fields[{$readOnly}][value]\"]");
        }
        self::assertSelectorNotExists('tr[data-field="parentWikidataIds"]', 'An alias of parentCommunities');
        self::assertSelectorNotExists('.alert.deleted');

        $form = $crawler->filter('#place-fields-form')->form([
            'place_fields[name][value]' => 'Église Saint-Georges de Lyon',
            'place_fields[name][explanation]' => 'https://saintgeorges.example',
            'place_fields[type][value]' => PlaceType::CHAPEL->value,
            // An integer is accepted as a float, which Twig displays as an integer
            'place_fields[latitude][value]' => '46',
            'place_fields[longitude][value]' => '4.8279',
        ]);
        $this->client->submit($form);
        self::assertResponseRedirects($editUrl);

        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-success', '4 champ(s) enregistré(s).');
        self::assertSelectorTextContains('h1', 'Église Saint-Georges de Lyon');
        self::assertSelectorTextContains('h1 .place-type', 'Chapelle');
        self::assertSelectorTextContains('tr[data-field="name"]', 'retenue');
        self::assertStringContainsString('#map=18/46/4.8279', (string) $crawler->filter('a.openstreetmap')->attr('href'));
        self::assertSame(46.0, $this->storedValue(FieldPlace::LATITUDE));
        self::assertSame('https://saintgeorges.example', $this->adminField(FieldPlace::NAME)?->explanation);
    }

    public function testResettingACoordinateResetsTheOther(): void
    {
        $this->client->loginUser($this->adminUser, 'admin');
        $editUrl = "/admin/places/{$this->place->id}/edit";
        $form = $this->client->request('GET', $editUrl)->filter('#place-fields-form')->form([
            'place_fields[latitude][value]' => '45.7581',
            'place_fields[longitude][value]' => '4.8279',
        ]);
        $this->client->submit($form);
        $crawler = $this->client->followRedirect();

        $this->client->submit($crawler->filter('form#reset-latitude')->form());
        self::assertResponseRedirects($editUrl);

        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-success', 'Les valeurs admin des champs « Latitude » et « Longitude » ont été supprimées.');
        self::assertNull($this->adminField(FieldPlace::LATITUDE));
        self::assertNull($this->adminField(FieldPlace::LONGITUDE));
        self::assertSame('https://www.openstreetmap.org/?mlat=45.757&mlon=4.827#map=18/45.757/4.827', $crawler->filter('a.openstreetmap')->attr('href'));
        self::assertSelectorNotExists('form#reset-latitude');
    }

    public function testResetWithoutAdminValue(): void
    {
        $this->client->loginUser($this->adminUser, 'admin');
        $this->client->request('GET', "/admin/places/{$this->place->id}/edit");
        $token = $this->resetToken();

        $this->client->request('POST', "/admin/places/{$this->place->id}/fields/city/reset", ['_token' => $token]);
        $this->client->followRedirect();

        self::assertSelectorTextContains('.alert-info', "Le champ « Ville » n'avait pas de valeur admin.");
    }

    public function testResetRequiresAnEditableFieldAndAValidCsrfToken(): void
    {
        $this->client->loginUser($this->adminUser, 'admin');
        $this->client->request('POST', "/admin/places/{$this->place->id}/fields/city/reset", ['_token' => 'wrong']);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', "/admin/places/{$this->place->id}/edit");
        $token = $this->resetToken();
        $this->client->request('POST', "/admin/places/{$this->place->id}/fields/state/reset", ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', "/admin/places/{$this->place->id}/fields/unknown/reset", ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testCreate(): void
    {
        $this->client->loginUser($this->adminUser, 'admin');
        $crawler = $this->client->request('GET', '/admin/places', ['commune' => self::LYON]);
        $crawler = $this->client->click($crawler->selectLink('Nouveau lieu')->link());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Nouveau lieu');
        self::assertSame('/admin/places?commune=69123', $crawler->selectLink('Retour à la liste')->attr('href'));
        self::assertCount(1, $crawler->filter('legend.required'), 'Only the name is marked as required');
        self::assertSelectorTextContains('legend.required', 'Nom');
        self::assertSelectorNotExists('[name="place_fields[state][value]"]');
        self::assertSame(
            ['', ...array_map(static fn (PlaceType $type): string => $type->value, PlaceType::cases())],
            $crawler->filter('[name="place_fields[type][value]"] option')->each(static fn (Crawler $option): string => (string) $option->attr('value')),
        );
        self::assertSelectorTextContains('[name="place_fields[type][value]"]', 'Salle paroissiale');

        $form = $crawler->filter('#place-fields-form')->form([
            'place_fields[name][value]' => 'Chapelle de l’Hôtel-Dieu',
            'place_fields[type][value]' => PlaceType::CHAPEL->value,
            'place_fields[latitude][value]' => '45.7578',
            'place_fields[longitude][value]' => '4.836',
        ]);
        // The options come from the autocomplete: the page only holds the selected ones
        $form['place_fields[parentCommunities][value]']->disableValidation()->setValue([(string) $this->parish->id?->toString()]);
        $form['place_fields[isParishChurch][value]']->tick();
        $this->client->submit($form);

        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression('#^/admin/places/[0-9a-f-]{36}/edit\?commune=69123$#', $location);

        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-success', 'Le lieu a été créé.');
        self::assertSelectorTextContains('h1', 'Chapelle de l’Hôtel-Dieu');
        self::assertSelectorTextContains('tr[data-field="parentCommunities"]', 'Paroisse Saint-Jean');
        self::assertSelectorTextContains('tr[data-field="isParishChurch"]', 'oui');
        self::assertSame('checked', $crawler->filter('[name="place_fields[isParishChurch][value]"]')->attr('checked'));

        // Indexed: the search finds it under its parish
        self::getContainer()->get(SearchHelperInterface::class)->refresh(SearchIndex::PLACE);
        $crawler = $this->client->request('GET', '/admin/places', ['commune' => self::LYON]);
        $group = $crawler->filter("tbody[data-parish-id='{$this->parish->id}']");
        self::assertStringContainsString('Chapelle de l’Hôtel-Dieu', $group->text());
        self::assertCount(1, $group->filter('tr.place .parish-church'));
    }

    public function testCreateWithoutANameIsRejected(): void
    {
        $places = $this->placeCount();
        $this->client->loginUser($this->adminUser, 'admin');
        $form = $this->client->request('GET', '/admin/places/new')->filter('#place-fields-form')->form(['place_fields[city][value]' => 'Lyon']);
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#place_fields_name', 'Ce champ est obligatoire pour créer un lieu.');
        self::assertInputValueSame('place_fields[city][value]', 'Lyon', 'The input of the admin is kept');
        self::assertSame($places, $this->placeCount());
    }

    public function testRejectedCreationDisplaysTheErrors(): void
    {
        $places = $this->placeCount();
        $this->client->loginUser($this->adminUser, 'admin');
        $form = $this->client->request('GET', '/admin/places/new')->filter('#place-fields-form')->form([
            'place_fields[name][value]' => 'Chapelle de l’Hôtel-Dieu',
            'place_fields[latitude][value]' => '45.7578',
        ]);
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#place-fields-form', '« Latitude » et « Longitude » : les deux coordonnées vont ensemble.');
        self::assertSame(1, substr_count((string) $this->client->getResponse()->getContent(), 'les deux coordonnées vont ensemble'), 'The error is displayed once');
        self::assertInputValueSame('place_fields[name][value]', 'Chapelle de l’Hôtel-Dieu', 'The input of the admin is kept');
        self::assertSame($places, $this->placeCount());
    }

    public function testCreationFormCsrfProtection(): void
    {
        $places = $this->placeCount();
        $this->client->loginUser($this->adminUser, 'admin');
        $this->client->request('POST', '/admin/places/new', [
            'place_fields' => ['name' => ['value' => 'Chapelle'], '_token' => 'csrf-token'],
        ], server: ['HTTP_ORIGIN' => 'https://attacker.example']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame($places, $this->placeCount());
    }

    /**
     * The checkbox shows the retained value, another agent's: submitting the page unchanged writes nothing.
     */
    public function testTheParishChurchBoxShowsTheRetainedValue(): void
    {
        $cathedral = $this->place('Cathédrale Saint-Jean', [
            FieldPlace::IS_PARISH_CHURCH->value => true,
            FieldPlace::PARENT_COMMUNITIES->value => new ArrayCollection([$this->parish]),
        ]);
        $this->client->loginUser($this->adminUser, 'admin');
        $editUrl = "/admin/places/{$cathedral->id}/edit";
        $crawler = $this->client->request('GET', $editUrl);

        self::assertSame('checked', $crawler->filter('[name="place_fields[isParishChurch][value]"]')->attr('checked'));
        self::assertSelectorNotExists('form#reset-isParishChurch', 'The admin agent has no value');

        $this->client->submit($crawler->filter('#place-fields-form')->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-info', 'Aucune modification.');
    }

    public function testASecondParishChurchIsRejected(): void
    {
        $this->place('Cathédrale Saint-Jean', [
            FieldPlace::IS_PARISH_CHURCH->value => true,
            FieldPlace::PARENT_COMMUNITIES->value => new ArrayCollection([$this->parish]),
        ]);
        $this->client->loginUser($this->adminUser, 'admin');
        $form = $this->client->request('GET', "/admin/places/{$this->place->id}/edit")->filter('#place-fields-form')->form([
            'place_fields[city][value]' => 'Lyon',
        ]);
        $form['place_fields[isParishChurch][value]']->tick();
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#place-fields-form .alert-danger', "« Église paroissiale » : « Cathédrale Saint-Jean » est déjà l'église paroissiale de « Paroisse Saint-Jean ». Décochez-la d'abord.");
        self::assertInputValueSame('place_fields[city][value]', 'Lyon', 'The input of the admin is kept');
        self::assertSelectorTextContains('tr[data-field="city"]', 'Aucune valeur', 'Nothing is written');
        self::assertNull($this->adminField(FieldPlace::IS_PARISH_CHURCH));
    }

    /**
     * Resetting the admin value of the cathedral would make the one of the scraper retained: a second parish church.
     * The names in the error are escaped.
     */
    public function testAResetWhichWouldMakeASecondParishChurchIsRejected(): void
    {
        $cathedral = $this->place('<b>Cathédrale</b>', [
            FieldPlace::IS_PARISH_CHURCH->value => true,
            FieldPlace::PARENT_COMMUNITIES->value => new ArrayCollection([$this->parish]),
        ]);
        $this->client->loginUser($this->adminUser, 'admin');
        $cathedralUrl = "/admin/places/{$cathedral->id}/edit";
        $this->client->submit($this->client->request('GET', $cathedralUrl)->filter('#place-fields-form')->form(['place_fields[isParishChurch][value]' => false]));
        $form = $this->client->request('GET', "/admin/places/{$this->place->id}/edit")->filter('#place-fields-form')->form();
        $form['place_fields[isParishChurch][value]']->tick();
        $this->client->submit($form);
        self::assertResponseRedirects();

        $crawler = $this->client->request('GET', $cathedralUrl);
        $this->client->submit($crawler->filter('form#reset-isParishChurch')->form());
        self::assertResponseRedirects($cathedralUrl);

        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-danger', "« Église paroissiale » : « Église Saint-Georges » est déjà l'église paroissiale de « Paroisse Saint-Jean ».");
        self::assertSelectorTextContains('h1', '<b>Cathédrale</b>', 'Escaped');
        self::assertCount(0, $crawler->filter('h1 b'));
        self::assertNull($crawler->filter('[name="place_fields[isParishChurch][value]"]')->attr('checked'), 'The admin value is kept');
    }

    public function testTheConflictingPlaceIsEscapedInTheErrors(): void
    {
        $this->place('<b>Cathédrale</b>', [
            FieldPlace::IS_PARISH_CHURCH->value => true,
            FieldPlace::PARENT_COMMUNITIES->value => new ArrayCollection([$this->parish]),
        ]);
        $this->client->loginUser($this->adminUser, 'admin');
        $form = $this->client->request('GET', "/admin/places/{$this->place->id}/edit")->filter('#place-fields-form')->form();
        $form['place_fields[isParishChurch][value]']->tick();
        $crawler = $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#place-fields-form .alert-danger', '« <b>Cathédrale</b> » est déjà');
        self::assertCount(0, $crawler->filter('#place-fields-form .alert-danger b'));
    }

    public function testMainFormCsrfProtection(): void
    {
        $this->client->loginUser($this->adminUser, 'admin');
        $this->client->request('POST', "/admin/places/{$this->place->id}/edit", [
            'place_fields' => ['city' => ['value' => 'Lyon'], '_token' => 'csrf-token'],
        ], server: ['HTTP_ORIGIN' => 'https://attacker.example']);

        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->adminField(FieldPlace::CITY));
    }

    public function testADeletedPlaceIsFlagged(): void
    {
        $deleted = $this->place('Ancienne chapelle', [
            FieldPlace::STATE->value => PlaceState::DELETED->value,
            FieldPlace::DELETION_REASON->value => PlaceDeletionReason::DESTROYED->value,
        ]);
        $this->client->loginUser($this->adminUser, 'admin');
        $this->client->request('GET', "/admin/places/{$deleted->id}/edit");

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.alert.deleted', 'Ce lieu est supprimé');
        self::assertSelectorTextContains('tr[data-field="deletionReason"]', 'destroyed');
    }

    public function testAPlaceWithoutPosition(): void
    {
        $place = $this->place('Chapelle sans position', []);
        $this->client->loginUser($this->adminUser, 'admin');
        $this->client->request('GET', "/admin/places/{$place->id}/edit");

        self::assertSelectorNotExists('a.openstreetmap');
        self::assertSelectorTextContains('.no-location', 'Sans position');
    }

    public function testUnknownPlace(): void
    {
        $this->client->loginUser($this->adminUser, 'admin');
        $this->client->request('GET', '/admin/places/'.Uuid::v7().'/edit');

        self::assertResponseStatusCodeSame(404);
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

    /**
     * The token of the reset forms: an admin value of the website gives one to the edit page.
     */
    private function resetToken(): string
    {
        DummyFieldFactory::createOne([
            'name' => FieldPlace::WEBSITE->value,
            'stringVal' => 'https://saintgeorges.example',
            'agent' => $this->adminUser->agent,
            'engine' => FieldEngine::HUMAN,
            'reliability' => FieldReliability::HIGH,
            'place' => $this->place,
        ]);
        $token = $this->client->request('GET', "/admin/places/{$this->place->id}/edit")->filter('form#reset-website input[name="_token"]')->attr('value');
        self::assertIsString($token);

        return $token;
    }

    private function adminField(FieldPlace $name): ?Field
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $place = $em->find(Place::class, $this->place->id);
        self::assertInstanceOf(Place::class, $place);
        foreach ($place->getFieldsByName($name) as $field) {
            if (AdminUser::AGENT_NAME === $field->agent->name) {
                return $field;
            }
        }

        return null;
    }

    private function storedValue(FieldPlace $name): mixed
    {
        return FieldValueNormalizer::normalize($this->adminField($name)?->getValue());
    }

    private function placeCount(): int
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getRepository(Place::class)->count();
    }
}
