<?php

declare(strict_types=1);

namespace App\Tests\FieldHolder\Community\Acceptance;

use App\Field\Domain\Enum\FieldCommunity;
use App\Field\Domain\Enum\FieldPlace;
use App\FieldHolder\Community\Domain\Enum\CommunityState;
use App\FieldHolder\Community\Domain\Enum\CommunityType;
use App\FieldHolder\Community\Domain\Service\SearchHelperInterface;
use App\FieldHolder\Place\Domain\Enum\PlaceDeletionReason;
use App\FieldHolder\Place\Domain\Enum\PlaceState;
use App\Shared\Domain\Enum\SearchIndex;
use App\Tests\Agent\DummyFactory\DummyAgentFactory;
use App\Tests\Field\DummyFactory\DummyFieldFactory;
use App\Tests\FieldHolder\Community\DummyFactory\DummyCommunityFactory;
use App\Tests\FieldHolder\Place\DummyFactory\DummyPlaceFactory;
use App\Tests\Helper\AcceptanceTestHelper;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Test\Factories;

/**
 * GET /communities?type=parish&near=<lat>,<lng>[&radius=<km>][&contactZipcodes[]=…].
 */
final class NearbyParishesTest extends AcceptanceTestHelper
{
    use Factories;

    private const array BELLECOUR = [45.7578, 4.8320];

    private const array SAINT_GEORGES = [45.7570, 4.8270];

    private const array CATHEDRAL = [45.7608, 4.8272];

    private const array FOURVIERE = [45.7623, 4.8225];

    private const array VILLEURBANNE = [45.7719, 4.8902];

    /** About 7.9 km from Bellecour */
    private const array VENISSIEUX = [45.6975, 4.8867];

    /** About 11.1 km */
    private const array SAINT_PRIEST = [45.6957, 4.9440];

    /** About 39.3 km */
    private const array BOURGOIN = [45.5863, 5.2738];

    /** About 61.1 km */
    private const array MACON = [46.3069, 4.8287];

    private const array PARIS = [48.8530, 2.3499];

    private SearchHelperInterface $searchHelper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->searchHelper = self::getContainer()->get(SearchHelperInterface::class);
        $this->searchHelper->deleteIndex(SearchIndex::PLACE);
        $this->searchHelper->createIndex(SearchIndex::PLACE);
        $this->searchHelper->putMapping(SearchIndex::PLACE);
    }

    public function testTheParishesAreSortedByTheDistanceOfTheirNearestPlace(): void
    {
        $saintJean = DummyCommunityFactory::parish('Saint-Jean');
        $fourviere = DummyCommunityFactory::parish('Fourvière');
        $villeurbanne = DummyCommunityFactory::parish('Villeurbanne');
        DummyPlaceFactory::located(self::FOURVIERE, [$fourviere]);
        // Its nearest place makes the distance of Fourvière
        DummyPlaceFactory::located(self::CATHEDRAL, [$saintJean, $fourviere]);
        DummyPlaceFactory::located(self::SAINT_GEORGES, [$saintJean]);
        DummyPlaceFactory::located(self::VILLEURBANNE, [$villeurbanne]);
        DummyPlaceFactory::located(self::PARIS, [DummyCommunityFactory::parish('Notre-Dame de Paris')]);
        // Places without parish are not parishes
        DummyPlaceFactory::located(self::BELLECOUR, []);

        $response = $this->nearby();

        self::assertSame([(string) $saintJean->id, (string) $fourviere->id, (string) $villeurbanne->id], self::ids($response));
        // In km, rounded to 10 m
        self::assertSame([0.4, 0.5, 4.78], array_column($response, 'distance'));
        self::assertSame('Saint-Jean', self::name($response[0]));
    }

    public function testTheRadiusIs10KmByDefaultAndUpTo50Km(): void
    {
        $parishes = [];
        foreach (['Lyon' => self::SAINT_GEORGES, 'Vénissieux' => self::VENISSIEUX, 'Saint-Priest' => self::SAINT_PRIEST, 'Bourgoin' => self::BOURGOIN, 'Mâcon' => self::MACON] as $name => $position) {
            $parishes[$name] = $parish = DummyCommunityFactory::parish($name);
            DummyPlaceFactory::located($position, [$parish]);
        }
        $ids = static fn (string ...$names): array => array_map(static fn (string $name): string => (string) $parishes[$name]->id, $names);

        self::assertSame($ids('Lyon', 'Vénissieux'), self::ids($this->nearby()));
        self::assertSame($ids('Lyon', 'Vénissieux', 'Saint-Priest'), self::ids($this->nearby(['radius' => '12'])));
        self::assertSame($ids('Lyon', 'Vénissieux', 'Saint-Priest', 'Bourgoin'), self::ids($this->nearby(['radius' => '50'])));
        self::assertSame($ids('Lyon'), self::ids($this->nearby(['radius' => '0.5'])));
        self::assertSame([], self::ids($this->nearby(['radius' => '0.00001'])));
    }

    public function testAnIndexedCommunityWhichIsNoLongerAParishIsLeftOut(): void
    {
        $parish = DummyCommunityFactory::parish('Saint-Jean');
        DummyPlaceFactory::located(self::CATHEDRAL, [$parish]);
        // Some agent says it isn't a parish, without reindexing its places
        $deanery = DummyCommunityFactory::createOne(['fields' => [
            DummyFieldFactory::createOne(['name' => FieldCommunity::TYPE->value, 'stringVal' => CommunityType::DEANERY->value]),
        ]]);
        $this->searchHelper->bulkIndex(SearchIndex::PLACE, ["place_{$deanery->id}"], [[
            'placeId' => 'place',
            'parishIds' => [(string) $deanery->id],
            'location' => ['lat' => self::SAINT_GEORGES[0], 'lon' => self::SAINT_GEORGES[1]],
        ]]);

        self::assertSame([(string) $parish->id], self::ids($this->nearby()));
    }

    public function testThePositionMayHaveSpacesAndNegativeCoordinates(): void
    {
        $parish = DummyCommunityFactory::parish('Saint-Jean');
        DummyPlaceFactory::located(self::CATHEDRAL, [$parish]);
        $antipode = DummyCommunityFactory::parish('Antipode');
        DummyPlaceFactory::located([-45.7608, -175.1728], [$antipode]);

        self::assertSame([(string) $parish->id], self::ids($this->nearby(['near' => ' 45.7578 , 4.8320 '])));
        self::assertSame([(string) $antipode->id], self::ids($this->nearby(['near' => '-45.7608,-175.1728'])));
    }

    public function testTheDistanceIsOnlyGivenToTheParishesFoundByProximity(): void
    {
        $parish = DummyCommunityFactory::parish('Saint-Jean', '69005');
        DummyPlaceFactory::located(self::CATHEDRAL, [$parish]);

        $collection = self::assertResponse($this->get('/communities', querystring: ['type' => CommunityType::PARISH->value]));
        self::assertSame([(string) $parish->id], self::ids($collection));
        self::assertArrayNotHasKey('distance', $collection[0]);
        self::assertArrayNotHasKey('distance', self::assertResponse($this->get("/communities/{$parish->id}")));
    }

    public function testDeletedParishesAreLeftOut(): void
    {
        $deleted = DummyCommunityFactory::parish('Saint-Georges', state: CommunityState::DELETED);
        DummyPlaceFactory::located(self::SAINT_GEORGES, [$deleted]);
        $active = DummyCommunityFactory::parish('Saint-Jean');
        DummyPlaceFactory::located(self::CATHEDRAL, [$active]);

        self::assertSame([(string) $active->id], self::ids($this->nearby()));
    }

    public function testDeletedPlacesAreLeftOut(): void
    {
        $parish = DummyCommunityFactory::parish('Saint-Jean');
        $deleted = DummyPlaceFactory::located(self::SAINT_GEORGES, [$parish]);
        DummyPlaceFactory::located(self::CATHEDRAL, [$parish]);
        $alone = DummyCommunityFactory::parish('Saint-Georges');
        $deletedToo = DummyPlaceFactory::located(self::SAINT_GEORGES, [$alone]);
        $this->em->clear();

        $agent = DummyAgentFactory::createOne();
        foreach ([$deleted, $deletedToo] as $place) {
            self::assertResponse($this->patchPlaceFields($place, $agent, [
                self::field(FieldPlace::STATE, PlaceState::DELETED->value),
                self::field(FieldPlace::DELETION_REASON, PlaceDeletionReason::DESTROYED->value),
            ]));
        }

        $response = $this->nearby();
        self::assertSame([(string) $parish->id], self::ids($response));
        // The next place makes the distance
        self::assertSame([0.5], array_column($response, 'distance'));
    }

    public function testTheParishesOfTheZipcodesFollowTheNearbyOnes(): void
    {
        $nearby = DummyCommunityFactory::parish('Saint-Jean', '69005');
        DummyPlaceFactory::located(self::CATHEDRAL, [$nearby]);
        DummyPlaceFactory::located(self::PARIS, [DummyCommunityFactory::parish('Paroisse de Paris', '75004')]);
        $zipcodeOnly = DummyCommunityFactory::parish('Sainte-Blandine', '69002');
        $otherZipcodeOnly = DummyCommunityFactory::parish('Ainay', '69002');
        DummyCommunityFactory::parish('Saint-Martin', '69002', CommunityState::DELETED);
        $deanery = DummyCommunityFactory::createOne(['fields' => [
            DummyFieldFactory::createOne(['name' => FieldCommunity::TYPE->value, 'stringVal' => CommunityType::DEANERY->value]),
            DummyFieldFactory::createOne(['name' => FieldCommunity::CONTACT_ZIPCODE->value, 'stringVal' => '69002']),
        ]]);

        $response = $this->nearby(['contactZipcodes' => ['69002', '69005']]);

        // Sorted by name, the nearby parish is not repeated
        self::assertSame([(string) $nearby->id, (string) $otherZipcodeOnly->id, (string) $zipcodeOnly->id], self::ids($response));
        self::assertNotContains((string) $deanery->id, self::ids($response));
        self::assertIsFloat($response[0]['distance']);
        self::assertArrayNotHasKey('distance', $response[1]);
        self::assertArrayNotHasKey('distance', $response[2]);
    }

    public function testTheResultsArePaged(): void
    {
        $parishes = [];
        foreach ([self::SAINT_GEORGES, self::CATHEDRAL, self::FOURVIERE] as $i => $position) {
            $parishes[] = $parish = DummyCommunityFactory::parish("Paroisse {$i}", '69002');
            DummyPlaceFactory::located($position, [$parish]);
        }
        $zipcodeOnly = DummyCommunityFactory::parish('Sainte-Blandine', '69002');

        $this->searchHelper->refresh(SearchIndex::PLACE);
        $pages = $distances = [];
        foreach ([1, 2, 3] as $page) {
            $response = self::assertResponse($this->get('/communities', headers: ['ACCEPT' => 'application/ld+json'], querystring: [
                'type' => CommunityType::PARISH->value,
                'near' => implode(',', self::BELLECOUR),
                'contactZipcodes' => ['69002'],
                'itemsPerPage' => 2,
                'page' => $page,
            ]));
            self::assertSame(4, $response['totalItems']);
            $pages[] = array_map(static fn (array $parish): string => $parish['id'], $response['member']);
            $distances[] = array_map(static fn (array $parish): ?float => $parish['distance'] ?? null, $response['member']);
        }

        self::assertSame([
            [(string) $parishes[0]->id, (string) $parishes[1]->id],
            [(string) $parishes[2]->id, (string) $zipcodeOnly->id],
            [],
        ], $pages);
        // The distances follow the parishes of each page
        self::assertSame([[0.4, 0.5], [0.89, null], []], $distances);
    }

    public function testNoParishNearby(): void
    {
        DummyPlaceFactory::located(self::PARIS, [DummyCommunityFactory::parish('Paris')]);

        self::assertSame([], $this->nearby());
    }

    /**
     * @param array<string, mixed> $query
     *
     * @dataProvider invalidSearchProvider
     */
    public function testAnInvalidSearchIsRefused(array $query, string $detail): void
    {
        $response = self::assertResponse($this->get('/communities', querystring: $query), Response::HTTP_BAD_REQUEST);

        self::assertSame($detail, $response['detail']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidSearchProvider(): iterable
    {
        $near = ['type' => 'parish', 'near' => '45.7578,4.8320'];

        $usage = 'near takes a single value and requires type=parish, radius requires near; they cannot be combined with name, wikidataId, parentWikidataId or itemsPerPage=0';

        yield 'radius above 50 km' => [[...$near, 'radius' => '50.01'], 'radius must be a number of km, greater than 0 and up to 50, "50.01" given'];
        yield 'radius of 0' => [[...$near, 'radius' => '0'], 'radius must be a number of km, greater than 0 and up to 50, "0" given'];
        yield 'radius which is not a number' => [[...$near, 'radius' => 'far'], 'radius must be a number of km, greater than 0 and up to 50, "far" given'];
        yield 'near without longitude' => [[...$near, 'near' => '45.7578'], 'near must be a "<latitude>,<longitude>" position, "45.7578" given'];
        yield 'near which is not a number' => [[...$near, 'near' => 'Lyon,France'], 'near must be a "<latitude>,<longitude>" position, "Lyon,France" given'];
        yield 'near out of the earth' => [[...$near, 'near' => '45,181'], 'near must be a "<latitude>,<longitude>" position, "45,181" given'];
        yield 'near several times' => [[...$near, 'near' => ['45.7578,4.8320']], $usage];
        yield 'radius without near' => [['type' => 'parish', 'radius' => '10'], $usage];
        yield 'near of dioceses' => [[...$near, 'type' => 'diocese'], $usage];
        yield 'near with a name' => [[...$near, 'name' => 'Saint-Jean'], $usage];
        yield 'a page of no parish' => [[...$near, 'itemsPerPage' => 0], $usage];
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return list<array<string, mixed>>
     */
    private function nearby(array $query = []): array
    {
        // As a search a second later would
        $this->searchHelper->refresh(SearchIndex::PLACE);

        return self::assertResponse($this->get('/communities', querystring: [
            'type' => CommunityType::PARISH->value,
            'near' => implode(',', self::BELLECOUR),
            ...$query,
        ]));
    }

    /**
     * @param list<array<string, mixed>> $response
     *
     * @return list<string>
     */
    private static function ids(array $response): array
    {
        return array_map(static fn (array $parish): string => $parish['id'], $response);
    }

    /**
     * @param array<string, mixed> $parish
     */
    private static function name(array $parish): ?string
    {
        foreach ($parish['fields'] as $field) {
            if (FieldCommunity::NAME->value === $field['name']) {
                return $field['value'];
            }
        }

        return null;
    }
}
