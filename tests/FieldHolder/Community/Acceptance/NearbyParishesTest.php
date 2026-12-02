<?php

declare(strict_types=1);

namespace App\Tests\FieldHolder\Community\Acceptance;

use App\Agent\Domain\Model\Agent;
use App\Field\Domain\Enum\FieldCommunity;
use App\Field\Domain\Enum\FieldEngine;
use App\Field\Domain\Enum\FieldPlace;
use App\Field\Domain\Enum\FieldReliability;
use App\Field\Domain\Model\Field;
use App\FieldHolder\Community\Domain\Enum\CommunityState;
use App\FieldHolder\Community\Domain\Enum\CommunityType;
use App\FieldHolder\Community\Domain\Model\Community;
use App\FieldHolder\Community\Domain\Service\SearchHelperInterface;
use App\FieldHolder\Place\Domain\Enum\PlaceDeletionReason;
use App\FieldHolder\Place\Domain\Enum\PlaceState;
use App\FieldHolder\Place\Domain\Model\Place;
use App\Shared\Domain\Enum\SearchIndex;
use App\Tests\Agent\DummyFactory\DummyAgentFactory;
use App\Tests\Field\DummyFactory\DummyFieldFactory;
use App\Tests\FieldHolder\Community\DummyFactory\DummyCommunityFactory;
use App\Tests\FieldHolder\Place\DummyFactory\DummyPlaceFactory;
use App\Tests\Helper\AcceptanceTestHelper;
use Doctrine\Common\Collections\ArrayCollection;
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
        $this->searchHelper->ensureIndex(SearchIndex::PLACE);
    }

    public function testTheParishesAreSortedByTheDistanceOfTheirNearestPlace(): void
    {
        $saintJean = $this->parish('Saint-Jean');
        $fourviere = $this->parish('Fourvière');
        $villeurbanne = $this->parish('Villeurbanne');
        $this->place(self::FOURVIERE, [$fourviere]);
        // Its nearest place makes the distance of Fourvière
        $this->place(self::CATHEDRAL, [$saintJean, $fourviere]);
        $this->place(self::SAINT_GEORGES, [$saintJean]);
        $this->place(self::VILLEURBANNE, [$villeurbanne]);
        $this->place(self::PARIS, [$this->parish('Notre-Dame de Paris')]);
        // Places without parish are not parishes
        $this->place(self::BELLECOUR, []);

        $response = $this->nearby();

        self::assertSame([(string) $saintJean->id, (string) $fourviere->id, (string) $villeurbanne->id], self::ids($response));
        self::assertDistances([self::SAINT_GEORGES, self::CATHEDRAL, self::VILLEURBANNE], $response);
        self::assertSame('Saint-Jean', self::name($response[0]));
    }

    public function testTheRadiusIs10KmByDefaultAndUpTo50Km(): void
    {
        $parishes = [];
        foreach (['Lyon' => self::SAINT_GEORGES, 'Vénissieux' => self::VENISSIEUX, 'Saint-Priest' => self::SAINT_PRIEST, 'Bourgoin' => self::BOURGOIN, 'Mâcon' => self::MACON] as $name => $position) {
            $parishes[$name] = $parish = $this->parish($name);
            $this->place($position, [$parish]);
        }
        $ids = static fn (string ...$names): array => array_map(static fn (string $name): string => (string) $parishes[$name]->id, $names);

        self::assertSame($ids('Lyon', 'Vénissieux'), self::ids($this->nearby()));
        self::assertSame($ids('Lyon', 'Vénissieux', 'Saint-Priest'), self::ids($this->nearby(['radius' => '12'])));
        self::assertSame($ids('Lyon', 'Vénissieux', 'Saint-Priest', 'Bourgoin'), self::ids($this->nearby(['radius' => '50'])));
        self::assertSame($ids('Lyon'), self::ids($this->nearby(['radius' => '0.5'])));
    }

    /**
     * The fallback of the parishes without located place: about 38 % of them.
     */
    public function testWithoutParishNearbyTheParishesOfTheZipcodesAreReturned(): void
    {
        $this->place(self::PARIS, [$this->parish('Paris')]);
        $sainteBlandine = $this->parish('Sainte-Blandine', '69002');
        $ainay = $this->parish('Ainay', '69002');

        $response = $this->nearby(['contactZipcodes' => ['69002']]);

        self::assertSame([(string) $ainay->id, (string) $sainteBlandine->id], self::ids($response));
        self::assertArrayNotHasKey('distance', $response[0]);
        self::assertArrayNotHasKey('distance', $response[1]);
    }

    /**
     * Until a place is written or app:index:places is run after a deployment.
     */
    public function testWithoutIndexTheParishesOfTheZipcodesAreReturned(): void
    {
        $parish = $this->parish('Sainte-Blandine', '69002');
        $this->searchHelper->deleteIndex(SearchIndex::PLACE);

        self::assertSame([(string) $parish->id], self::ids(self::assertResponse($this->get('/communities', querystring: [
            'type' => CommunityType::PARISH->value,
            'near' => implode(',', self::BELLECOUR),
            'contactZipcodes' => ['69002'],
        ]))));
    }

    public function testAnIndexedCommunityWhichIsNoLongerAParishIsLeftOut(): void
    {
        $parish = $this->parish('Saint-Jean');
        $this->place(self::CATHEDRAL, [$parish]);
        // Some agent says it isn't a parish, without reindexing its places
        $deanery = DummyCommunityFactory::createOne(['fields' => [
            DummyFieldFactory::createOne(['name' => FieldCommunity::TYPE->value, 'stringVal' => CommunityType::DEANERY->value]),
        ]]);
        $this->searchHelper->bulkIndex(SearchIndex::PLACE, ["place_{$deanery->id}"], [[
            'placeId' => 'place',
            'parishId' => (string) $deanery->id,
            'location' => ['lat' => self::SAINT_GEORGES[0], 'lon' => self::SAINT_GEORGES[1]],
        ]]);

        self::assertSame([(string) $parish->id], self::ids($this->nearby()));
    }

    public function testThePositionMayHaveSpacesAndNegativeCoordinates(): void
    {
        $parish = $this->parish('Saint-Jean');
        $this->place(self::CATHEDRAL, [$parish]);
        $antipode = $this->parish('Antipode');
        $this->place([-45.7608, -175.1728], [$antipode]);

        self::assertSame([(string) $parish->id], self::ids($this->nearby(['near' => ' 45.7578 , 4.8320 '])));
        self::assertSame([(string) $antipode->id], self::ids($this->nearby(['near' => '-45.7608,-175.1728'])));
    }

    public function testTheDistanceIsOnlyGivenToTheParishesFoundByProximity(): void
    {
        $parish = $this->parish('Saint-Jean', '69005');
        $this->place(self::CATHEDRAL, [$parish]);

        $collection = self::assertResponse($this->get('/communities', querystring: ['type' => CommunityType::PARISH->value]));
        self::assertSame([(string) $parish->id], self::ids($collection));
        self::assertArrayNotHasKey('distance', $collection[0]);
        self::assertArrayNotHasKey('distance', self::assertResponse($this->get("/communities/{$parish->id}")));
    }

    public function testDeletedParishesAreLeftOut(): void
    {
        $deleted = $this->parish('Saint-Georges');
        DummyFieldFactory::createOne(['community' => $deleted, 'name' => FieldCommunity::STATE->value, 'stringVal' => CommunityState::DELETED->value]);
        $this->place(self::SAINT_GEORGES, [$deleted]);
        $active = $this->parish('Saint-Jean');
        $this->place(self::CATHEDRAL, [$active]);

        self::assertSame([(string) $active->id], self::ids($this->nearby()));
    }

    public function testDeletedPlacesAreLeftOut(): void
    {
        $parish = $this->parish('Saint-Jean');
        $deleted = $this->place(self::SAINT_GEORGES, [$parish]);
        $this->place(self::CATHEDRAL, [$parish]);
        $alone = $this->parish('Saint-Georges');
        $deletedToo = $this->place(self::SAINT_GEORGES, [$alone]);
        $this->em->clear();

        $agent = DummyAgentFactory::createOne();
        foreach ([$deleted, $deletedToo] as $place) {
            $this->deletePlace($place, $agent);
        }

        $response = $this->nearby();
        self::assertSame([(string) $parish->id], self::ids($response));
        // The next place makes the distance
        self::assertDistances([self::CATHEDRAL], $response);
    }

    public function testTheParishesOfTheZipcodesFollowTheNearbyOnes(): void
    {
        $nearby = $this->parish('Saint-Jean', '69005');
        $this->place(self::CATHEDRAL, [$nearby]);
        $this->parish('Paroisse de Paris', '75004');
        $zipcodeOnly = $this->parish('Sainte-Blandine', '69002');
        $otherZipcodeOnly = $this->parish('Ainay', '69002');
        $deleted = $this->parish('Saint-Martin', '69002');
        DummyFieldFactory::createOne(['community' => $deleted, 'name' => FieldCommunity::STATE->value, 'stringVal' => CommunityState::DELETED->value]);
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
            $parishes[] = $parish = $this->parish("Paroisse {$i}", '69002');
            $this->place($position, [$parish]);
        }
        $zipcodeOnly = $this->parish('Sainte-Blandine', '69002');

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

    public function testAPageOfNoParishIsRefused(): void
    {
        $response = self::assertResponse($this->get('/communities', querystring: [
            'type' => CommunityType::PARISH->value,
            'near' => implode(',', self::BELLECOUR),
            'itemsPerPage' => 0,
        ]), Response::HTTP_BAD_REQUEST);

        self::assertSame('itemsPerPage must be greater than 0', $response['detail']);
    }

    public function testNoParishNearby(): void
    {
        $this->place(self::PARIS, [$this->parish('Paris')]);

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

        yield 'radius above 50 km' => [[...$near, 'radius' => '51'], 'radius must be a number of km, greater than 0 and up to 50, "51" given'];
        yield 'radius of 0' => [[...$near, 'radius' => '0'], 'radius must be a number of km, greater than 0 and up to 50, "0" given'];
        yield 'radius which is not a number' => [[...$near, 'radius' => 'far'], 'radius must be a number of km, greater than 0 and up to 50, "far" given'];
        yield 'near without longitude' => [[...$near, 'near' => '45.7578'], 'near must be "<latitude>,<longitude>", "45.7578" given'];
        yield 'near which is not a number' => [[...$near, 'near' => 'Lyon,France'], 'near must be "<latitude>,<longitude>", "Lyon,France" given'];
        yield 'near out of the earth' => [[...$near, 'near' => '91,4.83'], 'near must be a valid position, "91,4.83" given'];
        yield 'negative radius' => [[...$near, 'radius' => '-5'], 'radius must be a number of km, greater than 0 and up to 50, "-5" given'];
        yield 'radius just above 50 km' => [[...$near, 'radius' => '50.01'], 'radius must be a number of km, greater than 0 and up to 50, "50.01" given'];
        yield 'near with 3 coordinates' => [[...$near, 'near' => '45.7578,4.8320,0'], 'near must be "<latitude>,<longitude>", "45.7578,4.8320,0" given'];
        yield 'longitude out of the earth' => [[...$near, 'near' => '45,181'], 'near must be a valid position, "45,181" given'];
        yield 'near several times' => [[...$near, 'near' => ['45.7578,4.8320']], 'near and radius take a single value'];
        yield 'radius several times' => [[...$near, 'radius' => ['10']], 'near and radius take a single value'];
        yield 'radius without near' => [['type' => 'parish', 'radius' => '10'], 'radius requires near'];
        yield 'near without type' => [['near' => '45.7578,4.8320'], 'near requires type=parish'];
        yield 'near of dioceses' => [[...$near, 'type' => 'diocese'], 'near requires type=parish'];
        yield 'near with a name' => [[...$near, 'name' => 'Saint-Jean'], 'near cannot be combined with name, wikidataId or parentWikidataId'];
        yield 'near with a wikidata id' => [[...$near, 'wikidataId' => '1'], 'near cannot be combined with name, wikidataId or parentWikidataId'];
        yield 'near with a parent' => [[...$near, 'parentWikidataId' => '1'], 'near cannot be combined with name, wikidataId or parentWikidataId'];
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

    /**
     * The distances from Bellecour to the positions, as the crow flies, in km rounded to 10 m.
     *
     * @param list<array{float, float}>  $positions
     * @param list<array<string, mixed>> $response
     */
    private static function assertDistances(array $positions, array $response): void
    {
        self::assertCount(count($positions), $response);
        foreach ($positions as $i => [$latitude, $longitude]) {
            [$fromLatitude, $fromLongitude] = array_map(deg2rad(...), self::BELLECOUR);
            $haversine = sin((deg2rad($latitude) - $fromLatitude) / 2) ** 2
                + cos($fromLatitude) * cos(deg2rad($latitude)) * sin((deg2rad($longitude) - $fromLongitude) / 2) ** 2;
            $expected = 2 * 6371.0088 * asin(sqrt($haversine));

            self::assertIsFloat($response[$i]['distance']);
            self::assertEqualsWithDelta($expected, $response[$i]['distance'], 0.006);
            self::assertSame(round($response[$i]['distance'], 2), $response[$i]['distance']);
        }
    }

    private function parish(string $name, ?string $zipcode = null): Community
    {
        $fields = [
            DummyFieldFactory::createOne(['name' => FieldCommunity::TYPE->value, 'stringVal' => CommunityType::PARISH->value]),
            DummyFieldFactory::createOne(['name' => FieldCommunity::NAME->value, 'stringVal' => $name]),
        ];
        if (null !== $zipcode) {
            $fields[] = DummyFieldFactory::createOne(['name' => FieldCommunity::CONTACT_ZIPCODE->value, 'stringVal' => $zipcode]);
        }

        return DummyCommunityFactory::createOne(['fields' => $fields]);
    }

    /**
     * A place, indexed as an API write does.
     *
     * @param array{float, float} $position
     * @param list<Community>     $parishes
     */
    private function place(array $position, array $parishes): Place
    {
        $fields = [];
        foreach ([
            FieldPlace::LATITUDE->value => $position[0],
            FieldPlace::LONGITUDE->value => $position[1],
            FieldPlace::PARENT_COMMUNITIES->value => new ArrayCollection($parishes),
        ] as $name => $value) {
            $fields[] = DummyFieldFactory::createOne(['name' => $name, Field::getPropertyName(FieldPlace::from($name)) => $value]);
        }

        return DummyPlaceFactory::createOne(['fields' => $fields]);
    }

    private function deletePlace(Place $place, Agent $agent): void
    {
        $field = static fn (FieldPlace $name, string $value): array => [
            'name' => $name->value,
            'value' => $value,
            'reliability' => FieldReliability::HIGH,
            'engine' => FieldEngine::HUMAN,
        ];
        self::assertResponse($this->patch("/places/{$place->id}", $agent->apiKey, body: ['fields' => [
            $field(FieldPlace::STATE, PlaceState::DELETED->value),
            $field(FieldPlace::DELETION_REASON, PlaceDeletionReason::DESTROYED->value),
        ]]));
    }
}
