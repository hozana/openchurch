<?php

namespace App\FieldHolder\Community\Infrastructure\ElasticSearch;

use App\FieldHolder\Community\Domain\Enum\CommunityState;
use App\FieldHolder\Community\Domain\Model\Community;
use App\FieldHolder\Community\Domain\Repository\CommunityRepositoryInterface;
use App\FieldHolder\Community\Domain\Service\NearbyParish;
use App\FieldHolder\Community\Domain\Service\NearbyPlace;
use App\FieldHolder\Community\Domain\Service\SearchHelperInterface;
use App\FieldHolder\Community\Domain\Service\SearchResult;
use App\FieldHolder\Community\Domain\Service\SearchServiceInterface;
use App\FieldHolder\Place\Domain\Enum\PlaceState;
use App\Shared\Domain\Enum\SearchIndex;
use Elastic\Elasticsearch\Exception\ClientResponseException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

class OfficialElasticSearchService implements SearchServiceInterface
{
    public function __construct(
        private readonly SearchHelperInterface $elasticSearchHelper,
        private readonly CommunityRepositoryInterface $communityRepo,
    ) {
    }

    /** @return string[] */
    public function searchParishIds(string $text, ?string $dioceseId, int $limit, int $offset, bool $activeOnly = false): array
    {
        $body = $this->buildQueryForParishes(
            $text,
            $dioceseId,
            $limit,
            $offset,
        );
        if ($activeOnly) {
            $body['query'] = [
                'bool' => [
                    'must' => [$body['query']],
                    'must_not' => [['term' => ['state' => CommunityState::DELETED->value]]],
                ],
            ];
        }

        $results = $this->elasticSearchHelper->search(SearchIndex::PARISH, $body);

        return $this->extractHitIds($results);
    }

    public function searchParishes(string $text, ?string $dioceseId, int $limit, int $offset): SearchResult
    {
        $body = $this->buildQueryForParishes(
            $text,
            $dioceseId,
            $limit,
            $offset,
        );
        // Beyond 10,000 hits, Elasticsearch only returns a lower bound unless asked for the exact count
        $body['track_total_hits'] = true;

        $results = $this->elasticSearchHelper->search(SearchIndex::PARISH, $body);

        return new SearchResult($this->extractHitIds($results), $this->extractTotal($results));
    }

    /**
     * Extracts the total number of hits out of a raw (untyped) Elasticsearch response.
     *
     * @param array<mixed> $results
     */
    private function extractTotal(array $results): int
    {
        $hits = $results['hits'] ?? null;
        $total = is_array($hits) ? $hits['total'] ?? null : null;
        $value = is_array($total) ? $total['value'] ?? null : null;

        return is_int($value) ? $value : 0;
    }

    /**
     * Extracts document ids out of a raw (untyped) Elasticsearch response.
     *
     * @param array<mixed> $results
     *
     * @return list<string>
     */
    private function extractHitIds(array $results): array
    {
        $hits = $results['hits'] ?? null;
        if (!is_array($hits)) {
            return [];
        }

        $rows = $hits['hits'] ?? null;
        if (!is_array($rows)) {
            return [];
        }

        $ids = [];
        foreach ($rows as $row) {
            if (is_array($row) && is_string($row['_id'] ?? null)) {
                $ids[] = $row['_id'];
            }
        }

        return $ids;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildQueryForParishes(string $text, ?string $dioceseId, int $limit, int $offset): array
    {
        $analyzedText = transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $text);
        $analyzedText = false === $analyzedText ? '' : $analyzedText;

        if ('' === trim($analyzedText)) {
            return [
                'query' => null === $dioceseId
                    ? ['match_all' => new stdClass()]
                    : ['bool' => ['filter' => [['term' => ['dioceseId' => $dioceseId]]]]],
                // Homonyms are frequent: the id makes the order, and therefore the pagination, stable
                'sort' => [['parishName.french_sort' => ['order' => 'asc']], ['id' => ['order' => 'asc']]],
                'size' => $limit,
                'from' => $offset,
                '_source' => false,
            ];
        }

        $query = [
            'query' => [
                'bool' => [
                    'should' => [
                        // 1. Exact match for parish name (high boost)
                        [
                            'match' => [
                                'parishName.exact' => [
                                    'query' => $analyzedText,
                                    'analyzer' => 'exact_analyzer',
                                    'boost' => 5,
                                ],
                            ],
                        ],
                        // 2. prefix search search on parish
                        [
                            'prefix' => [
                                'parishName.edge_ngram' => [
                                    'value' => $analyzedText,
                                    'rewrite' => 'scoring_boolean',
                                    'boost' => str_word_count($text) > 2 ? 1 : 3,
                                ],
                            ],
                        ],
                        // 3. Approximate search on parish
                        [
                            'match' => [
                                'parishName' => [
                                    'query' => $analyzedText,
                                    'fuzziness' => 'AUTO',
                                    'prefix_length' => 2,
                                    'boost' => 1,
                                ],
                            ],
                        ],
                        // 4. exact search on diocese
                        [
                            'match' => [
                                'dioceseName.exact' => [
                                    'query' => $analyzedText,
                                    'analyzer' => 'exact_analyzer',
                                ],
                            ],
                        ],
                        // 5. Prefix search on diocese
                        [
                            'prefix' => [
                                'dioceseName.edge_ngram' => [
                                    'value' => $analyzedText,
                                    'rewrite' => 'scoring_boolean',
                                    'boost' => str_word_count($text) > 2 ? 1 : 3,
                                ],
                            ],
                        ],
                        // 6. Approximate search on diocese
                        [
                            'match' => [
                                'dioceseName' => [
                                    'query' => $analyzedText,
                                    'fuzziness' => 'AUTO',
                                    'prefix_length' => 2,
                                ],
                            ],
                        ],
                    ],
                    'minimum_should_match' => 1,
                ],
            ],
            'sort' => [
                ['_score' => ['order' => 'desc']],
                ['parishName.french_sort' => ['order' => 'asc']],
                ['id' => ['order' => 'asc']],
            ],
            'size' => $limit,
            'from' => $offset,
            '_source' => false,
        ];

        if (null !== $dioceseId) {
            $query['query']['bool']['must'] = [
                [
                    'term' => [
                        'dioceseId' => $dioceseId,
                    ],
                ],
            ];
        }

        return $query;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildQueryForDioceses(string $text, int $limit, int $offset): array
    {
        $analyzedText = transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $text);
        $analyzedText = false === $analyzedText ? '' : $analyzedText;

        if ('' === trim($analyzedText)) {
            return [
                'query' => ['match_all' => new stdClass()],
                'sort' => [['dioceseName.french_sort' => ['order' => 'asc']]],
                'size' => $limit,
                'from' => $offset,
                '_source' => false,
            ];
        }

        return [
            'query' => [
                'bool' => [
                    'should' => [
                        // 1. Boosted exact search
                        [
                            'match' => [
                                'dioceseName.exact' => [
                                    'query' => $analyzedText,
                                    'boost' => 5,
                                ],
                            ],
                        ],
                        // 2. Prefix search (short)
                        [
                            'prefix' => [
                                'dioceseName.edge_ngram' => [
                                    'value' => $analyzedText,
                                    'rewrite' => 'scoring_boolean',
                                    'boost' => str_word_count($text) > 2 ? 1 : 3,
                                ],
                            ],
                        ],
                        // 3. Approximate search
                        [
                            'match' => [
                                'dioceseName' => [
                                    'query' => $analyzedText,
                                    'fuzziness' => 'AUTO',
                                    'prefix_length' => 2,
                                    'boost' => 1,
                                ],
                            ],
                        ],
                    ],
                    'minimum_should_match' => 1,
                ],
            ],
            'sort' => [
                ['_score' => ['order' => 'desc']],
                ['dioceseName.french_sort' => ['order' => 'asc']],
            ],
            'size' => $limit,
            'from' => $offset,
            '_source' => false,  // We don't want the source, the _id will be enough
        ];
    }

    public function searchNearestParishes(float $latitude, float $longitude, float $radius, int $limit): array
    {
        $point = ['lat' => $latitude, 'lon' => $longitude];
        $query = [
            'query' => self::nearbyPlacesQuery($point, $radius, [['exists' => ['field' => 'parishId']]]),
            // The documents of a place share its distance: the parish id makes the order of the ties stable
            'sort' => [
                ['_geo_distance' => ['location' => $point, 'order' => 'asc', 'unit' => 'km']],
                ['parishId' => ['order' => 'asc']],
            ],
            // A parish has a document per place: keep the nearest one
            'collapse' => ['field' => 'parishId'],
            'size' => $limit,
            '_source' => false,
        ];

        $parishes = [];
        foreach ($this->searchPlaces($query) as $hit) {
            $parishId = self::keyword($hit['fields'], 'parishId');
            if (null !== $parishId) {
                $parishes[] = new NearbyParish($parishId, $hit['distance']);
            }
        }

        return $parishes;
    }

    public function searchNearbyPlaces(float $latitude, float $longitude, float $radius, int $limit): array
    {
        $point = ['lat' => $latitude, 'lon' => $longitude];
        $query = [
            'query' => self::nearbyPlacesQuery($point, $radius),
            // The documents of a place share its distance: the ids make the order of the ties stable
            'sort' => [
                ['_geo_distance' => ['location' => $point, 'order' => 'asc', 'unit' => 'km']],
                ['placeId' => ['order' => 'asc']],
                ['parishId' => ['order' => 'asc']],
            ],
            // Read from the doc values, without loading the source of each hit
            'docvalue_fields' => ['placeId', 'parishId'],
            'size' => $limit,
            '_source' => false,
        ];

        $places = [];
        foreach ($this->searchPlaces($query) as $hit) {
            $placeId = self::keyword($hit['fields'], 'placeId');
            if (null !== $placeId) {
                $places[] = new NearbyPlace($placeId, self::keyword($hit['fields'], 'parishId'), $hit['distance']);
            }
        }

        return $places;
    }

    public function findParish(string $id): ?Community
    {
        $document = $this->elasticSearchHelper->getDocument(SearchIndex::PARISH, $id);
        if ($document && is_string($document['id'] ?? null)) {
            return $this->communityRepo->ofId(Uuid::fromString($document['id']));
        }

        return null;
    }

    public function findDiocese(string $id): ?Community
    {
        $document = $this->elasticSearchHelper->getDocument(SearchIndex::DIOCESE, $id);
        if ($document && is_string($document['id'] ?? null)) {
            return $this->communityRepo->ofId(Uuid::fromString($document['id']));
        }

        return null;
    }

    /** @return string[] */
    public function searchDioceseIds(string $text, int $limit, int $offset): array
    {
        $body = $this->buildQueryForDioceses(
            $text,
            $limit,
            $offset,
        );
        $results = $this->elasticSearchHelper->search(SearchIndex::DIOCESE, $body);

        return array_unique($this->extractHitIds($results));
    }

    /** @return string[] */
    public function allParishes(?int $limit = 100, ?int $offset = 0): array
    {
        $results = $this->elasticSearchHelper->all(SearchIndex::PARISH, $offset ?? 0, $limit ?? 100);

        return $this->extractHitIds($results);
    }

    /** @return string[] */
    public function allDioceses(?int $limit = 100, ?int $offset = 0): array
    {
        $results = $this->elasticSearchHelper->all(SearchIndex::DIOCESE, $offset ?? 0, $limit ?? 100);

        return $this->extractHitIds($results);
    }

    /**
     * @param array<mixed> $fields the fields of a hit, each one a list of values
     */
    private static function keyword(array $fields, string $name): ?string
    {
        $values = $fields[$name] ?? null;
        $value = is_array($values) ? $values[0] ?? null : null;

        return is_string($value) ? $value : null;
    }

    /**
     * @param array{lat: float, lon: float} $point
     * @param list<array<string, mixed>>    $filters
     *
     * @return array<string, mixed>
     */
    private static function nearbyPlacesQuery(array $point, float $radius, array $filters = []): array
    {
        return ['bool' => [
            'filter' => [...$filters, ['geo_distance' => ['distance' => "{$radius}km", 'location' => $point]]],
            // Deleted places leave the index: in case a concurrent write left one
            'must_not' => [['term' => ['state' => PlaceState::DELETED->value]]],
        ]];
    }

    /**
     * Searches the places index, sorted by distance first.
     *
     * @param array<string, mixed> $query
     *
     * @return list<array{fields: array<mixed>, distance: float}> the hits: their fields and their distance in km
     */
    private function searchPlaces(array $query): array
    {
        try {
            $results = $this->elasticSearchHelper->search(SearchIndex::PLACE, $query);
        } catch (ClientResponseException $e) {
            // No index yet: no place was written since the deployment, nor was app:index:places run
            if (Response::HTTP_NOT_FOUND !== $e->getCode()) {
                throw $e;
            }

            return [];
        }

        $hits = $results['hits'] ?? null;
        $rows = is_array($hits) ? $hits['hits'] ?? null : null;
        $places = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $fields = is_array($row) ? $row['fields'] ?? null : null;
            $sort = is_array($row) ? $row['sort'] ?? null : null;
            $distance = is_array($sort) ? $sort[0] ?? null : null;
            if (is_array($fields) && (is_float($distance) || is_int($distance))) {
                $places[] = ['fields' => $fields, 'distance' => (float) $distance];
            }
        }

        return $places;
    }
}
