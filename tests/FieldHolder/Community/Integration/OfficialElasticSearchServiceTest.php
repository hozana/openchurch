<?php

declare(strict_types=1);

namespace App\Tests\FieldHolder\Community\Integration;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\FieldHolder\Community\Domain\Repository\CommunityRepositoryInterface;
use App\FieldHolder\Community\Domain\Service\NearbyParish;
use App\FieldHolder\Community\Domain\Service\NearbyPlace;
use App\FieldHolder\Community\Infrastructure\ElasticSearch\BulkIndexException;
use App\FieldHolder\Community\Infrastructure\ElasticSearch\OfficialElasticSearchHelper;
use App\FieldHolder\Community\Infrastructure\ElasticSearch\OfficialElasticSearchService;
use App\Shared\Domain\Enum\SearchIndex;

final class OfficialElasticSearchServiceTest extends ApiTestCase
{
    public OfficialElasticSearchHelper $elasticHelper;

    public OfficialElasticSearchService $elasticService;

    protected function setUp(): void
    {
        parent::setUp();

        /* @var OfficialElasticSearchHelper $elasticHelper */
        $this->elasticHelper = new OfficialElasticSearchHelper($_ENV['ELASTICSEARCH_IRI']);
        $this->elasticService = new OfficialElasticSearchService(
            $this->elasticHelper,
            self::getContainer()->get(CommunityRepositoryInterface::class),
        );

        $this->elasticHelper->deleteIndex(SearchIndex::DIOCESE);
        $this->elasticHelper->createIndex(SearchIndex::DIOCESE);
        $this->elasticHelper->putMapping(SearchIndex::DIOCESE);
        $this->elasticHelper->deleteIndex(SearchIndex::PARISH);
        $this->elasticHelper->createIndex(SearchIndex::PARISH);
        $this->elasticHelper->putMapping(SearchIndex::PARISH);
        $this->elasticHelper->deleteIndex(SearchIndex::PLACE);
        $this->elasticHelper->createIndex(SearchIndex::PLACE);
        $this->elasticHelper->putMapping(SearchIndex::PLACE);
    }

    public function testSimpleDioceseQuery(): void
    {
        $dioceseIds = [
            "Diocèse d'Avignon",
            "Diocèse d'Aire de Dax",
            'Diocèse de Beauvais, Noyon et Senlis',
            'Archidiocèse de Montpellier',
            'Diocèse de Montauban',
        ];

        $this->elasticHelper->bulkIndex(
            SearchIndex::DIOCESE,
            $dioceseIds,
            array_map(static fn (string $id) => ['dioceseName' => $id], $dioceseIds),
        );

        $this->elasticHelper->refresh(SearchIndex::DIOCESE);
        $ids = $this->elasticService->searchDioceseIds('Montauban', 3, 0);
        self::assertSame([0 => $dioceseIds[4]], $ids);

        // check if d' is a stopword
        $ids = $this->elasticService->searchDioceseIds("d'", 3, 0);
        self::assertCount(0, $ids);
    }

    public function testSimpleParihQuery(): void
    {
        $parishes = [
            ['dioceseName' => "Diocèse d'Amiens", 'parishName' => 'Paroisse Saint-Domice'],
            ['dioceseName' => "Diocèse d'Aire et Dax", 'parishName' => 'Paroisse Notre-Dame-du-Mont-Carmel'],
            ['dioceseName' => "Diocèse d'Autun, Chalon et Mâcon", 'parishName' => 'Paroisse Saint-Joseph-Ouvrier'],
            ['dioceseName' => "Archidiocèse d'Aix-en-Provence et Arles", 'parishName' => 'Unité pastorale Saint-Michel'],
            ['dioceseName' => "Diocèse d'Ajaccio", 'parishName' => 'Paroisse de Zonza'],
            ['dioceseName' => "Diocèse d'Aire et Dax", 'parishName' => 'Paroisse Saint-Pierre-Saint-Paul-du-Marsan'],
        ];

        $this->elasticHelper->bulkIndex(
            SearchIndex::PARISH,
            array_column($parishes, 'parishName'),
            array_map(static fn (array $parish) => ['parishName' => $parish['parishName'], 'dioceseName' => $parish['dioceseName']], $parishes),
        );
        $this->elasticHelper->refresh(SearchIndex::PARISH);

        $ids = $this->elasticService->searchParishIds('Joseph', null, 3, 0);
        self::assertSame([0 => $parishes[2]['parishName']], $ids);

        $ids = $this->elasticService->searchParishIds('carmeel', null, 3, 0);
        self::assertSame([0 => $parishes[1]['parishName']], $ids);

        // search by diocese name
        $ids = $this->elasticService->searchParishIds('Aire et Dax', null, 3, 0);
        self::assertSame([0 => $parishes[1]['parishName'], 1 => $parishes[5]['parishName']], $ids);

        // search by diocese name
        $ids = $this->elasticService->searchParishIds('Arles', null, 3, 0);
        self::assertSame([0 => $parishes[3]['parishName']], $ids);
    }

    public function testSearchParishesCountsAllMatchesAndFiltersByDiocese(): void
    {
        $parishes = [
            'p1' => ['dioceseId' => 'd1', 'dioceseName' => 'Diocèse de Valence', 'parishName' => 'Paroisse Saint-Marcel-du-Diois'],
            'p2' => ['dioceseId' => 'd1', 'dioceseName' => 'Diocèse de Valence', 'parishName' => 'Paroisse Notre-Dame-de-la-Valloire'],
            'p3' => ['dioceseId' => 'd2', 'dioceseName' => 'Archidiocèse de Paris', 'parishName' => "Paroisse Notre-Dame-d'Auteuil"],
        ];
        $this->elasticHelper->bulkIndex(SearchIndex::PARISH, array_keys($parishes), array_values($parishes));
        $this->elasticHelper->refresh(SearchIndex::PARISH);

        $result = $this->elasticService->searchParishes('notre dame', null, 1, 0);
        self::assertCount(1, $result->ids);
        self::assertSame(2, $result->total);

        $result = $this->elasticService->searchParishes('notre dame', 'd1', 10, 0);
        self::assertSame(['p2'], $result->ids);
        self::assertSame(1, $result->total);

        // Without text, the diocese filter still applies, and parishes are sorted by name
        $result = $this->elasticService->searchParishes('', 'd1', 10, 0);
        self::assertSame(['p2', 'p1'], $result->ids);
        self::assertSame(2, $result->total);

        $result = $this->elasticService->searchParishes('', null, 10, 0);
        self::assertSame(3, $result->total);
    }

    public function testSearchParishIdsCanLeaveDeletedParishesOut(): void
    {
        $parishes = [
            'p1' => ['dioceseName' => 'Diocèse de Bayeux', 'parishName' => 'Paroisse Saint-Remy-des-trois-rivières', 'state' => 'deleted'],
            'p2' => ['dioceseName' => 'Diocèse de Bayeux', 'parishName' => 'Paroisse Saint-Vigor-au-pays-athisien', 'state' => 'active'],
            'p3' => ['dioceseName' => 'Diocèse de Bayeux', 'parishName' => 'Paroisse Sainte-Anne-de-la-Varenne'],
        ];
        $this->elasticHelper->bulkIndex(SearchIndex::PARISH, array_keys($parishes), array_values($parishes));
        $this->elasticHelper->refresh(SearchIndex::PARISH);

        self::assertSame(['p1', 'p2', 'p3'], $this->elasticService->searchParishIds('', null, 10, 0), 'Deleted parishes are found by default');
        self::assertSame(['p2', 'p3'], $this->elasticService->searchParishIds('', null, 10, 0, activeOnly: true));
        self::assertSame([], $this->elasticService->searchParishIds('remy', null, 10, 0, activeOnly: true));
        self::assertSame(['p1'], $this->elasticService->searchParishIds('remy', null, 10, 0));
    }

    public function testBulkIndexReportsRejectedDocuments(): void
    {
        $this->expectException(BulkIndexException::class);
        $this->expectExceptionMessage('1 operation(s) failed: parish/p2:');

        // The mapping is strict: unknown properties are rejected
        $this->elasticHelper->bulkIndex(SearchIndex::PARISH, ['p1', 'p2'], [['parishName' => 'Paroisse 1'], ['unknownProperty' => 'x']]);
    }

    public function testBulkWriteIndexesAndDeletes(): void
    {
        $this->elasticHelper->bulkIndex(SearchIndex::PARISH, ['p1'], [['parishName' => 'Paroisse 1']]);

        // Deleting a missing document is not a failure
        $this->elasticHelper->bulkWrite(
            [['index' => SearchIndex::PARISH, 'id' => 'p2', 'body' => ['parishName' => 'Paroisse 2']]],
            [['index' => SearchIndex::PARISH, 'id' => 'p1'], ['index' => SearchIndex::DIOCESE, 'id' => 'missing']],
        );

        self::assertFalse($this->elasticHelper->existDocument(SearchIndex::PARISH, 'p1'));
        self::assertTrue($this->elasticHelper->existDocument(SearchIndex::PARISH, 'p2'));
    }

    public function testDeleteDocumentIgnoresMissingDocuments(): void
    {
        $this->elasticHelper->bulkIndex(SearchIndex::PARISH, ['p1'], [['parishName' => 'Paroisse 1']]);

        $this->elasticHelper->deleteDocument(SearchIndex::PARISH, 'p1');
        $this->elasticHelper->deleteDocument(SearchIndex::PARISH, 'p1');

        self::assertFalse($this->elasticHelper->existDocument(SearchIndex::PARISH, 'p1'));
    }

    public function testSearchDioceseOnSmallText(): void
    {
        $dioceses = [
            'Diocèse de Fréjus-Toulon',
            'Diocèse de France',
            "Diocèse d'Autun, Chalon et Mâcon",
            "Archidiocèse d'Aix-en-Provence et Arles",
            "Diocèse d'Ajaccio",
            'Archidiocèse de Montpellier',
        ];

        $this->elasticHelper->bulkIndex(
            SearchIndex::DIOCESE,
            $dioceses,
            array_map(static fn (string $dioceseName) => ['dioceseName' => $dioceseName], $dioceses),
        );
        $this->elasticHelper->refresh(SearchIndex::DIOCESE);

        self::assertSame(
            [
                'Diocèse de France',
                'Diocèse de Fréjus-Toulon',
            ],
            $this->elasticService->searchDioceseIds('fr', 6, 0)
        );
    }

    public function testSearchParish(): void
    {
        $parishes = [
            ['dioceseName' => 'Diocèse de Valence', 'parishName' => 'Paroisse Saint-Marcellin-Champagnat-en-Tricastin'],
            ['dioceseName' => 'Diocèse de Valence', 'parishName' => 'Paroisse Saint-Marcel-du-Diois'],
            ['dioceseName' => 'Diocèse de Valence', 'parishName' => 'Paroisse Notre-Dame-de-la-Valloire'],
            ['dioceseName' => 'Diocèse de Valence', 'parishName' => 'Paroisse Saint-Martin-de-la-Plaine-de-Valence'],
            ['dioceseName' => 'Archidiocèse de Paris', 'parishName' => "Paroisse Notre-Dame-d'Auteuil"],
            ['dioceseName' => 'Archidiocèse de Paris', 'parishName' => "Paroisse Notre-Dame-d'Espérance"],
            ['dioceseName' => 'Archidiocèse de Paris', 'parishName' => 'Paroisse Notre-Dame-de-Bonne-Nouvelle'],
            ['dioceseName' => '???', 'parishName' => "Paroisse de l'Oise"],
            ['dioceseName' => "Diocèse d'Arles", 'parishName' => 'Paroisse de Fos-sur-Mer'],
        ];

        $this->elasticHelper->bulkIndex(
            SearchIndex::PARISH,
            array_column($parishes, 'parishName'),
            array_map(static fn (array $parish) => ['parishName' => $parish['parishName'], 'dioceseName' => $parish['dioceseName']], $parishes),
        );
        $this->elasticHelper->refresh(SearchIndex::PARISH);

        $cases = [
            'm' => [
                'Paroisse Saint-Marcellin-Champagnat-en-Tricastin',
                'Paroisse Saint-Martin-de-la-Plaine-de-Valence',
                'Paroisse Saint-Marcel-du-Diois',
                'Paroisse de Fos-sur-Mer',
            ],
            'ma' => [
                'Paroisse Saint-Marcellin-Champagnat-en-Tricastin',
                'Paroisse Saint-Martin-de-la-Plaine-de-Valence',
                'Paroisse Saint-Marcel-du-Diois',
            ],
            'mar' => [
                'Paroisse Saint-Marcellin-Champagnat-en-Tricastin',
                'Paroisse Saint-Martin-de-la-Plaine-de-Valence',
                'Paroisse Saint-Marcel-du-Diois',
            ],
            'marc' => [
                'Paroisse Saint-Marcellin-Champagnat-en-Tricastin',
                'Paroisse Saint-Marcel-du-Diois',
                'Paroisse Saint-Martin-de-la-Plaine-de-Valence',
            ],
            'marcel' => [
                'Paroisse Saint-Marcellin-Champagnat-en-Tricastin',
                'Paroisse Saint-Marcel-du-Diois',
            ],
            'marcell' => [
                'Paroisse Saint-Marcellin-Champagnat-en-Tricastin',
                'Paroisse Saint-Marcel-du-Diois',
            ],
            'marcellin' => [
                'Paroisse Saint-Marcellin-Champagnat-en-Tricastin',
            ],
            'notre' => [
                "Paroisse Notre-Dame-d'Auteuil",
                "Paroisse Notre-Dame-d'Espérance",
                'Paroisse Notre-Dame-de-la-Valloire',
                'Paroisse Notre-Dame-de-Bonne-Nouvelle',
            ],
            'notre dame' => [
                "Paroisse Notre-Dame-d'Auteuil",
                "Paroisse Notre-Dame-d'Espérance",
                'Paroisse Notre-Dame-de-la-Valloire',
                'Paroisse Notre-Dame-de-Bonne-Nouvelle',
            ],
            'oise' => [
                "Paroisse de l'Oise",
            ],
            'me' => [
                'Paroisse de Fos-sur-Mer',
            ],
            'sur-me' => [
                'Paroisse de Fos-sur-Mer',
            ],
        ];

        foreach ($cases as $token => $expectedValues) {
            self::assertEquals(
                $expectedValues,
                $this->elasticService->searchParishIds($token, null, 6, 0),
                $token,
            );
        }
    }

    public function testParishWithDioceseName(): void
    {
        $parishes = [
            ['dioceseName' => 'Archidiocèse de Montpellier', 'parishName' => 'Paroisse Cathédrale'],
            ['dioceseName' => "Diocèse d'Aire et Dax", 'parishName' => 'Paroisse Notre-Dame-du-Mont-Carmel'],
            ['dioceseName' => 'Archidiocèse de Montpellier', 'parishName' => 'Paroisse Sainte Thérèse'],
            ['dioceseName' => "Archidiocèse d'Aix-en-Provence et Arles", 'parishName' => 'Unité pastorale Saint-Michel'],
            ['dioceseName' => "Diocèse d'Ajaccio", 'parishName' => 'Paroisse de Zonza'],
            ['dioceseName' => 'Archidiocèse de Montpellier', 'parishName' => 'Paroisse Sainte Bernadette'],
        ];

        $this->elasticHelper->bulkIndex(
            SearchIndex::PARISH,
            array_column($parishes, 'parishName'),
            array_map(static fn (array $parish) => ['parishName' => $parish['parishName'], 'dioceseName' => $parish['dioceseName']], $parishes),
        );
        $this->elasticHelper->refresh(SearchIndex::PARISH);

        $ids = $this->elasticService->searchParishIds('diocèse de', null, 10, 0);
        self::assertCount(0, $ids);

        $ids = $this->elasticService->searchParishIds('diocèse de Montpellier', null, 10, 0);
        self::assertSame([
            'Paroisse Cathédrale',
            'Paroisse Sainte Bernadette',
            'Paroisse Sainte Thérèse',
        ], $ids);

        $ids = $this->elasticService->searchParishIds('Montpellier', null, 10, 0);
        self::assertSame([
            'Paroisse Cathédrale',
            'Paroisse Sainte Bernadette',
            'Paroisse Sainte Thérèse',
        ], $ids);
    }

    public function testParishWithDioceseId(): void
    {
        $parishes = [
            ['dioceseId' => '1', 'dioceseName' => 'Archidiocèse de Montpellier', 'parishName' => 'Paroisse Cathédrale'],
            ['dioceseId' => '1', 'dioceseName' => "Diocèse d'Aire et Dax", 'parishName' => 'Paroisse Notre-Dame-du-Mont-Carmel'],
            ['dioceseId' => '1', 'dioceseName' => 'Archidiocèse de Montpellier', 'parishName' => 'Paroisse Sainte Thérèse'],
            ['dioceseId' => '2', 'dioceseName' => "Archidiocèse d'Aix-en-Provence et Arles", 'parishName' => 'Unité pastorale Saint-Michel'],
            ['dioceseId' => '2', 'dioceseName' => "Diocèse d'Ajaccio", 'parishName' => 'Paroisse de Zonza'],
            ['dioceseId' => '3', 'dioceseName' => 'Archidiocèse de Montpellier', 'parishName' => 'Paroisse Sainte Bernadette'],
        ];

        $this->elasticHelper->bulkIndex(
            SearchIndex::PARISH,
            array_column($parishes, 'parishName'),
            array_map(static fn (array $parish) => ['parishName' => $parish['parishName'], 'dioceseId' => $parish['dioceseId'], 'dioceseName' => $parish['dioceseName']], $parishes),
        );
        $this->elasticHelper->refresh(SearchIndex::PARISH);

        $ids = $this->elasticService->searchParishIds('diocèse de Montpellier', '1', 10, 0);
        self::assertSame([
            'Paroisse Cathédrale',
            'Paroisse Sainte Thérèse',
        ], $ids);

        $ids = $this->elasticService->searchParishIds('Montpellier', '2', 10, 0);
        self::assertCount(0, $ids);

        $ids = $this->elasticService->searchParishIds('Montpellier', '3', 10, 0);
        self::assertSame([
            'Paroisse Sainte Bernadette',
        ], $ids);
    }

    public function testStopwords(): void
    {
        $parishes = [
            ['dioceseName' => "Diocèse d'Amiens", 'parishName' => 'Paroisse Saint-Domice'],
            ['dioceseName' => "Diocèse d'Aire et Dax", 'parishName' => 'Paroisse Notre-Dame-du-Mont-Carmel'],
            ['dioceseName' => "Diocèse d'Autun, Chalon et Mâcon", 'parishName' => 'Paroisse Saint-Joseph-Ouvrier'],
            ['dioceseName' => "Archidiocèse d'Aix-en-Provence et Arles", 'parishName' => 'Unité pastorale Saint-Michel'],
            ['dioceseName' => "Diocèse d'Ajaccio", 'parishName' => 'Paroisse de Zonza'],
            ['dioceseName' => 'Archidiocèse de Montpellier', 'parishName' => 'Paroisse Sainte Bernadette'],
            ['dioceseName' => 'Saint Diocèse de France', 'parishName' => 'Paroisse Sainte Bernadette'],
        ];

        $this->elasticHelper->bulkIndex(
            SearchIndex::DIOCESE,
            array_column($parishes, 'dioceseName'),
            array_map(static fn (array $parish) => ['dioceseName' => $parish['dioceseName']], $parishes),
        );
        $this->elasticHelper->bulkIndex(
            SearchIndex::PARISH,
            array_column($parishes, 'parishName'),
            array_map(static fn (array $parish) => ['parishName' => $parish['parishName'], 'dioceseName' => $parish['dioceseName']], $parishes),
        );
        $this->elasticHelper->refresh(SearchIndex::DIOCESE);
        $this->elasticHelper->refresh(SearchIndex::PARISH);

        // check if d' is a stopword
        $ids = $this->elasticService->searchParishIds("d'", null, 3, 0);
        $ids = $this->elasticService->searchDioceseIds("d'", 3, 0);
        self::assertCount(0, $ids);

        // check if diocese is a stopword
        $ids = $this->elasticService->searchParishIds('diocese', null, 3, 0);
        self::assertCount(0, $ids);
        $ids = $this->elasticService->searchDioceseIds('diocese', 3, 0);
        self::assertCount(0, $ids);

        // check if archidiocese is a stopword
        $ids = $this->elasticService->searchParishIds('archidiocèse', null, 3, 0);
        self::assertCount(0, $ids);
        $ids = $this->elasticService->searchDioceseIds('archidiocèse', 3, 0);
        self::assertCount(0, $ids);

        // check if saint is a stopword
        $ids = $this->elasticService->searchParishIds('saint', null, 3, 0);
        self::assertCount(0, $ids);
        $ids = $this->elasticService->searchDioceseIds('saint', 3, 0);
        self::assertCount(0, $ids);

        // check if sainte is a stopword
        $ids = $this->elasticService->searchParishIds('sainte', null, 3, 0);
        self::assertCount(0, $ids);
        $ids = $this->elasticService->searchDioceseIds('sainte', 3, 0);
        self::assertCount(0, $ids);
    }

    public function testParishSortingWithoutFilter(): void
    {
        $parishes = [
            'Paroisse Saint-Domice',
            'Paroisse Notre-Dame-du-Mont-Carmel',
            'Paroisse Saint-Joseph-Ouvrier',
            'Unité pastorale Saint-Michel',
            'Paroisse de Zonza',
            'Paroisse Sainte Bernadette',
        ];

        $this->elasticHelper->bulkIndex(
            SearchIndex::PARISH,
            $parishes,
            array_map(static fn (string $parishName) => ['parishName' => $parishName], $parishes),
        );
        $this->elasticHelper->refresh(SearchIndex::PARISH);

        self::assertSame(
            [
                'Paroisse de Zonza',
                'Paroisse Notre-Dame-du-Mont-Carmel',
                'Paroisse Saint-Domice',
                'Paroisse Saint-Joseph-Ouvrier',
                'Paroisse Sainte Bernadette',
                'Unité pastorale Saint-Michel',
            ],
            $this->elasticService->searchParishIds('', null, 6, 0)
        );
    }

    public function testParishSortingWithFilter(): void
    {
        $parishes = [
            'Paroisse de Chateauneuf-les-Martigues/La-Mède',
            'Paroisse des Saintes-Maries-de-la-Mer',
            'Paroisse de Fos-sur-Mer',
            'Paroisse Saint-Joseph-Ouvrier',
            'Paroisse de Aos-sur-Mer',
        ];

        $this->elasticHelper->bulkIndex(
            SearchIndex::PARISH,
            $parishes,
            array_map(static fn (string $parishName) => ['parishName' => $parishName], $parishes),
        );
        $this->elasticHelper->refresh(SearchIndex::PARISH);

        self::assertSame(
            [
                'Paroisse de Aos-sur-Mer',
                'Paroisse de Fos-sur-Mer',
                'Paroisse des Saintes-Maries-de-la-Mer',
                'Paroisse de Chateauneuf-les-Martigues/La-Mède',
            ],
            $this->elasticService->searchParishIds('sur-me', null, 6, 0)
        );
    }

    public function testDioceseSorting(): void
    {
        $dioceses = [
            "Diocèse d'Amiens",
            "Diocèse d'Aire et Dax",
            "Diocèse d'Autun, Chalon et Mâcon",
            "Archidiocèse d'Aix-en-Provence et Arles",
            "Diocèse d'Ajaccio",
            'Archidiocèse de Montpellier',
        ];

        $this->elasticHelper->bulkIndex(
            SearchIndex::DIOCESE,
            $dioceses,
            array_map(static fn (string $dioceseName) => ['dioceseName' => $dioceseName], $dioceses),
        );
        $this->elasticHelper->refresh(SearchIndex::DIOCESE);

        self::assertSame(
            [
                "Archidiocèse d'Aix-en-Provence et Arles",
                'Archidiocèse de Montpellier',
                "Diocèse d'Aire et Dax",
                "Diocèse d'Ajaccio",
                "Diocèse d'Amiens",
                "Diocèse d'Autun, Chalon et Mâcon",
            ],
            $this->elasticService->searchDioceseIds('', 6, 0)
        );
    }

    public function testSearchNearbyParishes(): void
    {
        $this->indexPlaces([
            ['a', ['parish-b'], 45.7608, 4.8272],
            ['b', ['parish-b'], 45.7570, 4.8270],
            ['c', ['parish-a'], 45.7623, 4.8225],
            ['d', [], 45.7578, 4.8320],
            // Out of the radius
            ['e', ['parish-c'], 48.8530, 2.3499],
        ]);

        $parishes = $this->elasticService->searchNearbyParishes(45.7578, 4.8320, 10, 10);

        // The nearest place of each parish makes its distance
        self::assertSame(['parish-b', 'parish-a'], array_map(static fn (NearbyParish $parish): string => $parish->id, $parishes));
        self::assertEqualsWithDelta(0.398, $parishes[0]->distance, 0.002);
        self::assertEqualsWithDelta(0.891, $parishes[1]->distance, 0.002);
    }

    public function testSearchNearbyParishesOrdersTheTiesAndKeepsTheLimit(): void
    {
        $this->indexPlaces([['a', ['parish-c', 'parish-a', 'parish-b'], 45.76, 4.83]]);

        $parishes = $this->elasticService->searchNearbyParishes(45.7578, 4.8320, 10, 2);

        self::assertSame(['parish-a', 'parish-b'], array_map(static fn (NearbyParish $parish): string => $parish->id, $parishes));
    }

    public function testSearchNearbyPlaces(): void
    {
        $this->indexPlaces([
            ['cathedral', ['parish-b'], 45.7608, 4.8272],
            ['saint-georges', ['parish-b', 'parish-a'], 45.7570, 4.8270],
            ['hotel-dieu', [], 45.7578, 4.8360],
            // About 7.9 km away
            ['venissieux', ['parish-c'], 45.6975, 4.8867],
        ]);

        $places = $this->elasticService->searchNearbyPlaces(45.7578, 4.8320, 5, 100);

        self::assertSame(
            [['hotel-dieu', []], ['saint-georges', ['parish-a', 'parish-b']], ['cathedral', ['parish-b']]],
            array_map(static fn (NearbyPlace $place): array => [$place->placeId, $place->parishIds], $places),
        );
        self::assertEqualsWithDelta(0.311, $places[0]->distance, 0.002);
        self::assertCount(2, $this->elasticService->searchNearbyPlaces(45.7578, 4.8320, 5, 2));
    }

    /**
     * @param list<array{string, list<string>, float, float}> $places ids, parish ids and positions
     */
    private function indexPlaces(array $places): void
    {
        $ids = $bodies = [];
        foreach ($places as [$placeId, $parishIds, $latitude, $longitude]) {
            $ids[] = $placeId;
            $bodies[] = ['placeId' => $placeId, 'parishIds' => $parishIds, 'location' => ['lat' => $latitude, 'lon' => $longitude]];
        }
        $this->elasticHelper->bulkIndex(SearchIndex::PLACE, $ids, $bodies);
        $this->elasticHelper->refresh(SearchIndex::PLACE);
    }
}
