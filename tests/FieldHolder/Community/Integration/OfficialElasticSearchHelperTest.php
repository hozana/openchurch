<?php

declare(strict_types=1);

namespace App\Tests\FieldHolder\Community\Integration;

use App\FieldHolder\Community\Domain\Service\SearchHelperInterface;
use App\Shared\Domain\Enum\SearchIndex;
use Elastic\Elasticsearch\Exception\ClientResponseException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @see \App\FieldHolder\Community\Infrastructure\ElasticSearch\OfficialElasticSearchHelper
 */
final class OfficialElasticSearchHelperTest extends KernelTestCase
{
    private SearchHelperInterface $searchHelper;

    protected function setUp(): void
    {
        $this->searchHelper = self::getContainer()->get(SearchHelperInterface::class);
        $this->searchHelper->deleteIndex(SearchIndex::PLACE);
    }

    public function testDeleteByQueryAlsoDeletesTheDocumentsIndexedSinceTheLastRefresh(): void
    {
        $this->searchHelper->ensureIndex(SearchIndex::PLACE);
        // Not refreshed yet
        $this->searchHelper->bulkIndex(SearchIndex::PLACE, ['deleted', 'kept'], [
            ['placeId' => 'deleted', 'location' => ['lat' => 0.0, 'lon' => 0.0]],
            ['placeId' => 'kept', 'location' => ['lat' => 0.0, 'lon' => 0.0]],
        ]);

        $this->searchHelper->deleteByQuery(SearchIndex::PLACE, ['term' => ['placeId' => 'deleted']]);

        $this->searchHelper->refresh(SearchIndex::PLACE);
        self::assertNull($this->searchHelper->getDocument(SearchIndex::PLACE, 'deleted'));
        self::assertNotNull($this->searchHelper->getDocument(SearchIndex::PLACE, 'kept'));
    }

    public function testDeleteByQueryHasNothingToDeleteInAMissingIndex(): void
    {
        $this->searchHelper->deleteByQuery(SearchIndex::PLACE, ['match_all' => (object) []]);

        // Nor is the index created
        $this->expectExceptionCode(404);
        $this->searchHelper->search(SearchIndex::PLACE);
    }

    public function testDeleteByQueryReportsTheOtherErrors(): void
    {
        $this->searchHelper->ensureIndex(SearchIndex::PLACE);

        $this->expectException(ClientResponseException::class);
        $this->searchHelper->deleteByQuery(SearchIndex::PLACE, ['unknown_query' => []]);
    }

    public function testEnsureIndexCreatesTheIndexWithItsMappingOnce(): void
    {
        $this->searchHelper->ensureIndex(SearchIndex::PLACE);
        $this->searchHelper->bulkIndex(SearchIndex::PLACE, ['place'], [['placeId' => 'place', 'location' => ['lat' => 45.76, 'lon' => 4.83]]]);

        // The existing index and its documents are kept
        $this->searchHelper->ensureIndex(SearchIndex::PLACE);

        $this->searchHelper->refresh(SearchIndex::PLACE);
        $results = $this->searchHelper->search(SearchIndex::PLACE, [
            'query' => ['geo_distance' => ['distance' => '1km', 'location' => ['lat' => 45.76, 'lon' => 4.83]]],
        ]);
        self::assertSame('place', $results['hits']['hits'][0]['_id'] ?? null);
    }

    public function testTheMappingIsStrict(): void
    {
        $this->searchHelper->ensureIndex(SearchIndex::PLACE);

        $this->expectExceptionMessage('mapping set to strict, dynamic introduction of [unknown]');
        $this->searchHelper->bulkIndex(SearchIndex::PLACE, ['place'], [['placeId' => 'place', 'unknown' => 'value']]);
    }
}
