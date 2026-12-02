<?php

declare(strict_types=1);

namespace App\Tests\Admin\Acceptance;

use App\Admin\Application\NearbyPlacesSearch;
use App\Admin\Domain\Exception\CommunesUnavailableException;
use App\Admin\Domain\Model\AdminUser;
use App\Admin\Domain\Service\CommuneDirectoryInterface;
use App\Field\Domain\Enum\FieldCommunity;
use App\Field\Domain\Enum\FieldPlace;
use App\Field\Domain\Model\Field;
use App\FieldHolder\Community\Domain\Enum\CommunityState;
use App\FieldHolder\Community\Domain\Enum\CommunityType;
use App\FieldHolder\Community\Domain\Model\Community;
use App\FieldHolder\Community\Domain\Service\NearbyParish;
use App\FieldHolder\Community\Domain\Service\NearbyPlace;
use App\FieldHolder\Community\Domain\Service\SearchHelperInterface;
use App\FieldHolder\Community\Domain\Service\SearchServiceInterface;
use App\FieldHolder\Place\Domain\Enum\PlaceType;
use App\FieldHolder\Place\Domain\Model\Place;
use App\Shared\Domain\Enum\SearchIndex;
use App\Tests\Admin\DummyFactory\DummyAdminUserFactory;
use App\Tests\Field\DummyFactory\DummyFieldFactory;
use App\Tests\FieldHolder\Community\DummyFactory\DummyCommunityFactory;
use App\Tests\FieldHolder\Place\DummyFactory\DummyPlaceFactory;
use Doctrine\Common\Collections\ArrayCollection;
use Elastic\Transport\Exception\NoNodeAvailableException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Zenstruck\Foundry\Test\Factories;

/**
 * The places around a commune, grouped by parish. The communes come from tests/Admin/Fixtures/communes.json: Lyon
 * (69123) is centered on 45.758, 4.8351.
 */
final class AdminPlaceTest extends WebTestCase
{
    use Factories;

    private const string LYON = '69123';

    private KernelBrowser $client;

    private SearchHelperInterface $searchHelper;

    private AdminUser $adminUser;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->searchHelper = self::getContainer()->get(SearchHelperInterface::class);
        $this->searchHelper->deleteIndex(SearchIndex::PLACE);
        $this->searchHelper->ensureIndex(SearchIndex::PLACE);
        $this->adminUser = DummyAdminUserFactory::createOne(['email' => 'admin@openchurch.test']);
    }

    public function testAnonymousUsersAreRedirectedToTheLoginPage(): void
    {
        $this->client->request('GET', '/admin/places', ['commune' => self::LYON]);
        self::assertResponseRedirects('http://localhost/admin/login');

        $this->client->request('GET', '/admin/places/search-communes', ['query' => 'lyon']);
        self::assertResponseRedirects('http://localhost/admin/login');
    }

    public function testTheMenuLeadsToTheSearch(): void
    {
        $this->client->loginUser($this->adminUser, 'admin');
        $crawler = $this->client->request('GET', '/admin/parishes');

        $crawler = $this->client->click($crawler->selectLink('Lieux de culte')->link());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Lieux de culte');
        self::assertSelectorExists('.no-search');
        self::assertCount(0, $crawler->filter('table.places-by-parish'), 'Nothing is searched before a commune is chosen');
        self::assertSame('10', $crawler->filter('#place-search-radius option[selected]')->attr('value'), 'The radius of the API by default');
    }

    public function testTheParishesComeInTheOrderOfTheApiWithTheirPlacesNearestFirst(): void
    {
        $saintJean = $this->parish('Paroisse Saint-Jean');
        $fourviere = $this->parish('Paroisse de Fourvière');
        $villeurbanne = $this->parish('Paroisse de Villeurbanne');
        $byZipcode = $this->parish('Paroisse du presbytère', zipcode: '69003');
        $this->place('Église Saint-Georges', [45.7570, 4.8270], [$saintJean], PlaceType::CHURCH);
        $this->place('Cathédrale Saint-Jean', [45.7608, 4.8272], [$saintJean], PlaceType::CATHEDRAL, isParishChurch: true);
        $this->place('Basilique de Fourvière', [45.7623, 4.8225], [$fourviere], PlaceType::CHURCH, isParishChurch: true);
        $this->place('Église Sainte-Blandine', [45.7719, 4.8902], [$villeurbanne], PlaceType::CHURCH);
        // About 63 km away
        $this->place('Cathédrale de Mâcon', [46.3069, 4.8287], [$villeurbanne], PlaceType::CATHEDRAL);

        $crawler = $this->search(self::LYON);

        self::assertResponseIsSuccessful();
        self::assertSame('Lyon (69001, 69002, 69003…)', $crawler->filter('#place-search-commune option[selected]')->text());
        self::assertSame(
            [
                'Paroisse Saint-Jean' => [
                    ['Église Saint-Georges', 'Église', '640 m', false],
                    ['Cathédrale Saint-Jean', 'Cathédrale', '690 m', true],
                ],
                'Paroisse de Fourvière' => [['Basilique de Fourvière', 'Église', '1,1 km', true]],
                'Paroisse de Villeurbanne' => [['Église Sainte-Blandine', 'Église', '4,5 km', false]],
                'Paroisse du presbytère' => [],
            ],
            self::groups($crawler),
        );

        $saintJeanGroup = $crawler->filter("tbody[data-parish-id='{$saintJean->id}']");
        self::assertSame('640 m', $saintJeanGroup->filter('tr.parish td.distance')->text(), 'The distance of its nearest place');
        self::assertSame("/admin/parishes/{$saintJean->id}/edit", $saintJeanGroup->filter('a.action-edit')->attr('href'));
        $zipcodeGroup = $crawler->filter("tbody[data-parish-id='{$byZipcode->id}']");
        self::assertSame('Code postal', $zipcodeGroup->filter('tr.parish td.distance')->text());
        self::assertStringContainsString("d'après son code postal", $zipcodeGroup->filter('tr.no-place')->text());
        self::assertSelectorNotExists('tbody.without-parish');
        self::assertSelectorTextContains('.results-count', '4 paroisse(s) proposée(s).');

        // The admin shows what the apps suggest: the API around the centre of the commune, with its zip codes
        self::assertSame(
            $this->apiParishIds(self::LYON, '45.758,4.8351', 10, ['69001', '69002', '69003', '69004', '69005', '69006', '69007', '69008', '69009']),
            $crawler->filter('tbody.parish-group')->each(static fn (Crawler $group): string => $group->attr('data-parish-id') ?? ''),
            'The admin shows what the apps suggest',
        );
    }

    public function testThePlacesWithoutParishComeLast(): void
    {
        $saintJean = $this->parish('Paroisse Saint-Jean');
        $deleted = $this->parish('Paroisse supprimée', state: CommunityState::DELETED);
        $this->place('Cathédrale Saint-Jean', [45.7608, 4.8272], [$saintJean], PlaceType::CATHEDRAL);
        $this->place('Chapelle de l’Hôtel-Dieu', [45.7578, 4.8360], [], PlaceType::CHAPEL);
        // Its parish was deleted: the apps don't suggest it
        $this->place('Chapelle orpheline', [45.7590, 4.8340], [$deleted], PlaceType::CHAPEL);
        // Also of a parish shown: not without parish
        $this->place('Crypte Saint-Irénée', [45.7570, 4.8200], [$deleted, $saintJean], PlaceType::CRYPT);

        $crawler = $this->search(self::LYON);

        self::assertSame(
            [
                'Paroisse Saint-Jean' => [
                    ['Cathédrale Saint-Jean', 'Cathédrale', '690 m', false],
                    ['Crypte Saint-Irénée', 'Crypte', '1,2 km', false],
                ],
                'Sans paroisse' => [
                    ['Chapelle de l’Hôtel-Dieu', 'Chapelle', '70 m', false],
                    ['Chapelle orpheline', 'Chapelle', '140 m', false],
                ],
            ],
            self::groups($crawler),
        );
        self::assertSelectorNotExists('tbody.without-parish tr.parish a.action-edit', 'No parish to edit');
        self::assertSelectorNotExists('tr.more-places');
    }

    public function testTheRadius(): void
    {
        $saintJean = $this->parish('Paroisse Saint-Jean');
        $venissieux = $this->parish('Paroisse de Vénissieux');
        $this->place('Cathédrale Saint-Jean', [45.7608, 4.8272], [$saintJean], PlaceType::CATHEDRAL);
        // About 7.9 km away
        $this->place('Église de Vénissieux', [45.6975, 4.8867], [$venissieux], PlaceType::CHURCH);

        $crawler = $this->search(self::LYON, ['radius' => '5']);
        self::assertSame(['Paroisse Saint-Jean'], array_keys(self::groups($crawler)));
        self::assertSame('5', $crawler->filter('#place-search-radius option[selected]')->attr('value'));

        $crawler = $this->search(self::LYON, ['radius' => '10']);
        self::assertSame(['Paroisse Saint-Jean', 'Paroisse de Vénissieux'], array_keys(self::groups($crawler)));

        // A radius which isn't offered falls back to the default one
        $crawler = $this->search(self::LYON, ['radius' => '7']);
        self::assertSame(['Paroisse Saint-Jean', 'Paroisse de Vénissieux'], array_keys(self::groups($crawler)));
        self::assertSame('10', $crawler->filter('#place-search-radius option[selected]')->attr('value'));
        $crawler = $this->search(self::LYON, ['radius' => 'far']);
        self::assertSame('10', $crawler->filter('#place-search-radius option[selected]')->attr('value'));
    }

    public function testTheParishesArePaged(): void
    {
        // A parish every 111 m northward, beyond a page
        for ($i = 1; $i <= NearbyPlacesSearch::PAGE_SIZE + 1; ++$i) {
            $parish = $this->parish(sprintf('Paroisse %02d', $i));
            $this->place(sprintf('Église %02d', $i), [45.758 + $i / 1000, 4.8351], [$parish], PlaceType::CHURCH);
        }
        // Then the parishes found by zip code, then the places without parish
        $this->parish('Paroisse du presbytère', zipcode: '69002');
        $this->place('Chapelle de l’Hôtel-Dieu', [45.7578, 4.8360], [], PlaceType::CHAPEL);

        $crawler = $this->search(self::LYON, ['radius' => '5']);
        $groups = array_keys(self::groups($crawler));
        self::assertCount(NearbyPlacesSearch::PAGE_SIZE, $groups);
        self::assertSame(['Paroisse 01', 'Paroisse 02'], array_slice($groups, 0, 2));
        self::assertSame('Paroisse 20', end($groups));
        self::assertSelectorTextContains('.results-count', '22 paroisse(s) proposée(s).');

        $this->client->click($crawler->filter('.pagination a.page-link')->selectLink('2')->link());
        $crawler = $this->client->getCrawler();
        self::assertSame(
            [
                // Its places too are on its page
                'Paroisse 21' => [['Église 21', 'Église', '2,3 km', false]],
                'Paroisse du presbytère' => [],
                // On the last page only
                'Sans paroisse' => [['Chapelle de l’Hôtel-Dieu', 'Chapelle', '70 m', false]],
            ],
            self::groups($crawler),
        );
        self::assertSame(['commune' => self::LYON, 'radius' => '5', 'page' => '2'], self::query($this->client->getRequest()->getRequestUri()));

        // Beyond the last page, the last one
        $crawler = $this->search(self::LYON, ['radius' => '5', 'page' => '9']);
        self::assertSame(['Paroisse 21', 'Paroisse du presbytère', 'Sans paroisse'], array_keys(self::groups($crawler)));
        // An invalid page, the first one
        foreach (['0', '-1', 'abc'] as $page) {
            $crawler = $this->search(self::LYON, ['radius' => '5', 'page' => $page]);
            self::assertResponseIsSuccessful();
            self::assertSame('Paroisse 01', array_key_first(self::groups($crawler)), "Page {$page}");
        }
    }

    /**
     * The autocomplete widget of EasyAdmin appends "&query=…" to the URL it is given.
     */
    public function testTheAutocompleteWidgetFindsTheCommunes(): void
    {
        $crawler = $this->search('');
        $endpointUrl = $crawler->filter('#place-search-commune')->attr('data-ea-autocomplete-endpoint-url');
        self::assertNotNull($endpointUrl);

        $this->client->request('GET', $endpointUrl.'&query='.rawurlencode('villeur'));

        self::assertResponseIsSuccessful();
        self::assertSame([['entityId' => '69266', 'entityAsString' => 'Villeurbanne (69100)']], self::autocompleteResults($this->client));
    }

    /**
     * Too many places within the radius: the farthest ones are left out, and the admin is told so.
     */
    public function testTheLeftOutPlacesAreReported(): void
    {
        $parishId = $this->parish('Paroisse Saint-Jean')->id?->toString();
        self::assertNotNull($parishId);
        // The nearest documents are those of stored places; the farther ones are only counted
        $documents = [];
        foreach (['Chapelle A', 'Chapelle B'] as $i => $name) {
            $placeId = $this->place($name, [45.758, 4.8351], [], PlaceType::CHAPEL)->id?->toString();
            self::assertNotNull($placeId);
            $documents[] = new NearbyPlace($placeId, null, ($i + 1) / 1000);
        }
        for ($i = count($documents) + 1; $i <= NearbyPlacesSearch::MAX_PLACES; ++$i) {
            $documents[] = new NearbyPlace("place-{$i}", null, $i / 1000);
        }
        $searchService = $this->createStub(SearchServiceInterface::class);
        $searchService->method('searchNearestParishes')->willReturn([new NearbyParish($parishId, 0.2)]);
        // Its places are beyond the documents returned
        $searchService->method('searchNearbyPlaces')->willReturn($documents);
        self::getContainer()->set(SearchServiceInterface::class, $searchService);
        // A reboot would bring the real service back
        $this->client->disableReboot();

        $this->search(self::LYON);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.alert-warning.truncated', 'Trop de lieux dans ce rayon : les plus éloignés ne sont pas affichés. Réduisez le rayon.');
        self::assertSelectorTextContains("tbody[data-parish-id='{$parishId}'] tr.no-place", 'Ses lieux dans le rayon ne sont pas affichés');
        self::assertSame(['Chapelle A', 'Chapelle B'], $this->client->getCrawler()->filter('tbody.without-parish tr.place td.place-name')->each(static fn (Crawler $name): string => trim($name->text())));
        self::assertSelectorTextContains('tbody.without-parish tr.more-places', sprintf('Et %d lieu(x) sans paroisse plus éloigné(s), non affiché(s).', NearbyPlacesSearch::MAX_PLACES - NearbyPlacesSearch::MAX_PLACES_WITHOUT_PARISH));
    }

    public function testTheSearchBeingUnavailableIsReported(): void
    {
        $searchService = $this->createStub(SearchServiceInterface::class);
        $searchService->method('searchNearestParishes')->willThrowException(new NoNodeAvailableException('No alive nodes'));
        self::getContainer()->set(SearchServiceInterface::class, $searchService);
        // A reboot would bring the real service back
        $this->client->disableReboot();

        $crawler = $this->search(self::LYON);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.alert-danger', 'La recherche est momentanément indisponible.');
        self::assertCount(0, $crawler->filter('table.places-by-parish'));
        self::assertSame('Lyon (69001, 69002, 69003…)', $crawler->filter('#place-search-commune option[selected]')->text(), 'The commune stays chosen');
    }

    public function testTheCommunesBeingUnavailableIsReported(): void
    {
        $communeDirectory = $this->createStub(CommuneDirectoryInterface::class);
        $communeDirectory->method('ofCode')->willThrowException(new CommunesUnavailableException('Could not download the communes'));
        $communeDirectory->method('search')->willThrowException(new CommunesUnavailableException('Could not download the communes'));
        self::getContainer()->set(CommuneDirectoryInterface::class, $communeDirectory);
        // A reboot would bring the real service back
        $this->client->disableReboot();

        $crawler = $this->search(self::LYON);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.alert-danger', 'La liste des communes est momentanément indisponible.');
        self::assertCount(0, $crawler->filter('table.places-by-parish'));

        $this->client->request('GET', '/admin/places/search-communes', ['query' => 'lyon']);
        self::assertResponseStatusCodeSame(503);
        self::assertSame([], self::autocompleteResults($this->client));
    }

    public function testNothingNearby(): void
    {
        $crawler = $this->search('42218');

        self::assertResponseIsSuccessful();
        self::assertSame('Saint-Étienne (42000, 42100)', $crawler->filter('#place-search-commune option[selected]')->text());
        self::assertSelectorTextContains('td.no-results', 'Aucune paroisse ni aucun lieu dans ce rayon.');
        self::assertSelectorTextContains('.results-count', '0 paroisse(s) proposée(s).');
    }

    public function testAnUnknownCommune(): void
    {
        $crawler = $this->search('<b>99999</b>');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.alert-warning', 'La commune <b>99999</b> est inconnue.');
        self::assertCount(0, $crawler->filter('.alert-warning b'), 'The input is escaped');
        self::assertCount(0, $crawler->filter('table.places-by-parish'));
        self::assertCount(0, $crawler->filter('#place-search-commune option[selected]'));
    }

    public function testCommunesAutocomplete(): void
    {
        $this->client->loginUser($this->adminUser, 'admin');

        $this->client->request('GET', '/admin/places/search-communes', ['query' => 'lyon']);

        self::assertResponseIsSuccessful();
        self::assertSame([
            'results' => [
                ['entityId' => '69123', 'entityAsString' => 'Lyon (69001, 69002, 69003…)'],
                ['entityId' => '69385', 'entityAsString' => 'Lyon 5e Arrondissement (69005)'],
                ['entityId' => '27377', 'entityAsString' => 'Lyons-la-Forêt (27480)'],
            ],
            'next_page' => null,
        ], json_decode((string) $this->client->getResponse()->getContent(), true));

        $this->client->request('GET', '/admin/places/search-communes', ['query' => 'st etienne']);
        self::assertSame([['entityId' => '42218', 'entityAsString' => 'Saint-Étienne (42000, 42100)']], self::autocompleteResults($this->client));

        $this->client->request('GET', '/admin/places/search-communes', ['query' => '69100']);
        self::assertSame([['entityId' => '69266', 'entityAsString' => 'Villeurbanne (69100)']], self::autocompleteResults($this->client));

        $this->client->request('GET', '/admin/places/search-communes');
        self::assertSame([], self::autocompleteResults($this->client));
    }

    /**
     * @param array<string, string> $query
     */
    private function search(string $commune, array $query = []): Crawler
    {
        // As a search a second later would
        $this->searchHelper->refresh(SearchIndex::PLACE);
        $this->client->loginUser($this->adminUser, 'admin');

        return $this->client->request('GET', '/admin/places', ['commune' => $commune, ...$query]);
    }

    /**
     * The parishes suggested by the API, all at once.
     *
     * @param list<string> $zipcodes
     *
     * @return list<string>
     */
    private function apiParishIds(string $commune, string $near, int $radius, array $zipcodes): array
    {
        $apiHost = self::getContainer()->getParameter('host_api');
        self::assertIsString($apiHost);
        $this->client->request('GET', "{$apiHost}/communities?".http_build_query([
            'type' => CommunityType::PARISH->value,
            'near' => $near,
            'radius' => $radius,
            'contactZipcodes' => $zipcodes,
            'itemsPerPage' => 100,
        ]), server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful("The API search around {$commune}");
        $parishes = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($parishes);

        return array_map(static fn (array $parish): string => $parish['id'], $parishes);
    }

    /**
     * The groups of the page, each one with its places: name, type, distance and whether it's the parish church.
     *
     * @return array<string, list<array{string, string, string, bool}>>
     */
    private static function groups(Crawler $crawler): array
    {
        $groups = [];
        $crawler->filter('table.places-by-parish tbody.parish-group, table.places-by-parish tbody.without-parish')->each(static function (Crawler $group) use (&$groups): void {
            $name = trim(preg_replace('/\s+/', ' ', $group->filter('tr.parish .parish-name')->text()) ?? '');
            $groups[str_starts_with($name, 'Sans paroisse') ? 'Sans paroisse' : $name] = $group->filter('tr.place')->each(static fn (Crawler $place): array => [
                trim(str_replace('Église paroissiale :', '', $place->filter('td.place-name')->text())),
                $place->filter('td')->eq(1)->text(),
                $place->filter('td.distance')->text(),
                $place->filter('.parish-church')->count() > 0,
            ]);
        });

        return $groups;
    }

    /**
     * @return array<string, string>
     */
    private static function query(string $uri): array
    {
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);

        /** @var array<string, string> $query */
        return $query;
    }

    /**
     * @return list<array{entityId: string, entityAsString: string}>
     */
    private static function autocompleteResults(KernelBrowser $client): array
    {
        $response = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertIsArray($response);

        return $response['results'];
    }

    private function parish(string $name, ?string $zipcode = null, ?CommunityState $state = null): Community
    {
        $fields = [
            DummyFieldFactory::createOne(['name' => FieldCommunity::TYPE->value, 'stringVal' => CommunityType::PARISH->value]),
            DummyFieldFactory::createOne(['name' => FieldCommunity::NAME->value, 'stringVal' => $name]),
        ];
        if (null !== $zipcode) {
            $fields[] = DummyFieldFactory::createOne(['name' => FieldCommunity::CONTACT_ZIPCODE->value, 'stringVal' => $zipcode]);
        }
        if ($state instanceof CommunityState) {
            $fields[] = DummyFieldFactory::createOne(['name' => FieldCommunity::STATE->value, 'stringVal' => $state->value]);
        }

        return DummyCommunityFactory::createOne(['fields' => $fields]);
    }

    /**
     * A place, indexed as an API write does.
     *
     * @param array{float, float} $position
     * @param list<Community>     $parishes
     */
    private function place(string $name, array $position, array $parishes, PlaceType $type, bool $isParishChurch = false): Place
    {
        $values = [
            FieldPlace::NAME->value => $name,
            FieldPlace::TYPE->value => $type->value,
            FieldPlace::LATITUDE->value => $position[0],
            FieldPlace::LONGITUDE->value => $position[1],
            FieldPlace::PARENT_COMMUNITIES->value => new ArrayCollection($parishes),
        ];
        if ($isParishChurch) {
            $values[FieldPlace::IS_PARISH_CHURCH->value] = true;
        }

        $fields = [];
        foreach ($values as $fieldName => $value) {
            $fields[] = DummyFieldFactory::createOne(['name' => $fieldName, Field::getPropertyName(FieldPlace::from($fieldName)) => $value]);
        }

        return DummyPlaceFactory::createOne(['fields' => $fields]);
    }
}
