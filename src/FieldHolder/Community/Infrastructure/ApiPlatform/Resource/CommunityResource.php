<?php

declare(strict_types=1);

namespace App\FieldHolder\Community\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\QueryParameter;
use App\Field\Domain\Model\Field;
use App\FieldHolder\Community\Application\NearbyParishSearch;
use App\FieldHolder\Community\Domain\Model\Community;
use App\FieldHolder\Community\Infrastructure\ApiPlatform\Input\CommunityWikidataInput;
use App\FieldHolder\Community\Infrastructure\ApiPlatform\State\Processor\CreateCommunityProcessor;
use App\FieldHolder\Community\Infrastructure\ApiPlatform\State\Processor\UpdateCommunityProcessor;
use App\FieldHolder\Community\Infrastructure\ApiPlatform\State\Processor\UpsertCommunityProcessor;
use App\FieldHolder\Community\Infrastructure\ApiPlatform\State\Provider\CommunityCollectionProvider;
use App\FieldHolder\Community\Infrastructure\ApiPlatform\State\Provider\CommunityItemProvider;
use Symfony\Component\Serializer\Annotation\Groups;
use Symfony\Component\Uid\Uuid;

#[ApiResource(shortName: 'Community', operations: [
    new Post(
        uriTemplate: '/communities',
        status: 200,
        normalizationContext: ['groups' => ['communities']],
        security: 'is_granted("ROLE_AGENT")',
        processor: CreateCommunityProcessor::class,
    ),
    new Patch(
        uriTemplate: '/communities/{id}',
        status: 200,
        normalizationContext: ['groups' => ['communities']],
        securityPostDenormalize: 'is_granted("ROLE_AGENT")',
        provider: CommunityItemProvider::class,
        processor: UpdateCommunityProcessor::class,
    ),
    new Put(
        uriTemplate: '/communities/upsert',
        status: 200,
        input: CommunityWikidataInput::class,
        processor: UpsertCommunityProcessor::class,
    ),
    new GetCollection(
        normalizationContext: ['groups' => ['communities']],
        provider: CommunityCollectionProvider::class,
        // Documentation only: CommunityCollectionProvider reads the values from the query string
        parameters: [
            'type' => new QueryParameter(schema: ['type' => 'string'], description: 'Type of the communities'),
            'wikidataId' => new QueryParameter(schema: ['type' => 'integer'], description: 'Wikidata id of the community'),
            'parentWikidataId' => new QueryParameter(schema: ['type' => 'integer'], description: 'Wikidata id of the parent community'),
            'name' => new QueryParameter(schema: ['type' => 'string'], description: 'Full-text search on the name, requires a type'),
            // No constraint derived from the schema: a single zip code is ignored by the provider, not rejected
            'contactZipcodes' => new QueryParameter(schema: ['type' => 'array', 'items' => ['type' => 'string']], description: 'Zip codes of the contact address. With near, the parishes having one of them follow the nearby ones, sorted by name, without distance', constraints: []),
            'near' => new QueryParameter(schema: ['type' => 'string', 'example' => '45.7578,4.8320'], description: 'Requires type=parish: the parishes having an active place within the radius of this "<latitude>,<longitude>" position, nearest first, with the distance of their nearest place (km, rounded to 10 m). Cannot be combined with name, wikidataId and parentWikidataId', constraints: []),
            'radius' => new QueryParameter(schema: ['type' => 'number', 'default' => NearbyParishSearch::DEFAULT_RADIUS, 'exclusiveMinimum' => 0, 'maximum' => NearbyParishSearch::MAX_RADIUS], description: 'Requires near: the radius of the search, in km', constraints: []),
        ],
    ),
    new Get(
        normalizationContext: ['groups' => ['communities', 'community']],
        provider: CommunityItemProvider::class,
    ),
], cacheHeaders: [
    'public' => true,
    'max_age' => 3600,
])]
final class CommunityResource
{
    /**
     * Ids of the communities that replace this one. Only on the item: on the collection, it would take a query per community.
     *
     * @var list<Uuid>
     */
    #[Groups(['community'])]
    public array $replacedBy = [];

    /**
     * @param Field[] $fields
     */
    public function __construct(
        #[Groups(['communities'])]
        #[ApiProperty(readable: true, writable: false, identifier: true)]
        public ?Uuid $id = null,

        #[Groups(['communities'])]
        public array $fields = [],

        /** In km, from the given point to the nearest place of the parish: only for the parishes found by proximity */
        #[Groups(['communities'])]
        #[ApiProperty(readable: true, writable: false)]
        public ?float $distance = null,
    ) {
    }

    public static function fromModel(Community $community, ?float $distance = null): self
    {
        return new self(
            $community->id,
            $community->fields->toArray(),
            $distance,
        );
    }
}
