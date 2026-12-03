<?php

declare(strict_types=1);

namespace App\FieldHolder\Community\Infrastructure\Doctrine;

use App\FieldHolder\Community\Domain\Enum\CommunityState;
use App\FieldHolder\Community\Domain\Model\Community;
use App\FieldHolder\Community\Domain\Repository\CommunityRepositoryInterface;
use App\Shared\Infrastructure\Doctrine\DoctrineRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use SortDirection;
use Symfony\Component\Uid\Uuid;

/**
 * @extends DoctrineRepository<Community>
 */
final class DoctrineCommunityRepository extends DoctrineRepository implements CommunityRepositoryInterface
{
    private const string ENTITY_CLASS = Community::class;

    private const string ALIAS = 'community';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    public function ofId(Uuid $communityId): ?Community
    {
        return $this->em->find(self::ENTITY_CLASS, $communityId);
    }

    public function add(Community $community): void
    {
        $this->em->persist($community);
    }

    public function addSelectField(): static
    {
        return $this->join(self::ALIAS, 'fields', 'fields')
            ->addSelect('fields')
        ;
    }

    /**
     * @param array<Uuid> $ids
     */
    public function ofIds(?array $ids): static
    {
        if (null === $ids || [] == $ids) {
            return $this;
        }

        return
            $this->filter(static function (QueryBuilder $qb) use ($ids): void {
                $qb->addSelect('FIELD(community.id, :ids) AS HIDDEN orderField')
                    ->andWhere('community.id IN (:ids)')
                    ->setParameter('ids', array_map(static fn (Uuid $id) => $id->toBinary(), $ids))
                    ->addOrderBy('orderField')
                ;
            });
    }

    public function ids(): array
    {
        /** @var list<string> $ids */
        $ids = $this->query()->select('community.id')->resetDQLPart('orderBy')->getQuery()->getSingleColumnResult();

        return array_map(Uuid::fromBinary(...), $ids);
    }

    public function withType(?string $value): static
    {
        if (!$value) {
            return $this;
        }

        return
            $this->filter(static function (QueryBuilder $qb) use ($value): void {
                $qb->andWhere("
                        EXISTS (SELECT 1 FROM App\\Field\\Domain\\Model\\Field f_type
                        WHERE f_type.community = community
                        AND f_type.name = 'type' AND f_type.stringVal = :valueType)
                    ")
                    ->setParameter('valueType', $value)
                ;
            });
    }

    public function withWikidataId(?int $value): static
    {
        if (!$value) {
            return $this;
        }

        return
            $this->filter(static function (QueryBuilder $qb) use ($value): void {
                $qb->andWhere("
                        EXISTS (SELECT 1 FROM App\\Field\\Domain\\Model\\Field f_wikidata
                        WHERE f_wikidata.community = community
                        AND f_wikidata.name = 'wikidataId' AND f_wikidata.intVal = :valueWikidata)
                    ")
                    ->setParameter('valueWikidata', $value)
                ;
            });
    }

    public function withContactZipcodes(?array $values): static
    {
        if (null === $values || [] == $values) {
            return $this;
        }

        return
            $this->filter(static function (QueryBuilder $qb) use ($values): void {
                $qb->andWhere("
                        EXISTS (SELECT 1 FROM App\\Field\\Domain\\Model\\Field f_contact_zipcodes
                        WHERE f_contact_zipcodes.community = community
                        AND f_contact_zipcodes.name = 'contactZipcode' AND f_contact_zipcodes.stringVal IN(:valueZipcodes))
                    ")
                    ->setParameter('valueZipcodes', $values)
                ;
            });
    }

    public function withWikidataIds(?array $wikidataIds): static
    {
        if (null === $wikidataIds || [] === $wikidataIds) {
            return $this;
        }

        return
            $this->filter(static function (QueryBuilder $qb) use ($wikidataIds): void {
                $qb->andWhere("
                        EXISTS (SELECT 1 FROM App\\Field\\Domain\\Model\\Field f_wikidata
                        WHERE f_wikidata.community = community
                        AND f_wikidata.name = 'wikidataId' AND f_wikidata.intVal IN(:valueWikidataIds))
                    ")
                    ->setParameter('valueWikidataIds', $wikidataIds)
                ;
            });
    }

    public function withActive(): static
    {
        return
            $this->filter(static function (QueryBuilder $qb): void {
                $qb->andWhere("
                        NOT EXISTS (SELECT 1 FROM App\\Field\\Domain\\Model\\Field f_is_active
                        WHERE f_is_active.community = community
                        AND f_is_active.name = 'state' AND f_is_active.stringVal = :deleted)
                    ")
                    ->setParameter('deleted', CommunityState::DELETED->value)
                ;
            });
    }

    public function withParentCommunityId(?Uuid $parentId): static
    {
        if (!$parentId instanceof Uuid) {
            return $this;
        }

        return
            $this->filter(static function (QueryBuilder $qb) use ($parentId): void {
                $qb->andWhere("
                        EXISTS (SELECT 1 FROM App\\Field\\Domain\\Model\\Field f_community_parent_id
                        WHERE f_community_parent_id.community = community
                        AND f_community_parent_id.name = 'parentCommunityId' AND IDENTITY(f_community_parent_id.communityVal) = :valueParentCommunity)
                    ")
                    ->setParameter('valueParentCommunity', $parentId->toBinary())
                ;
            });
    }

    public function sortByName(): static
    {
        return $this->sort(static function (QueryBuilder $qb): void {
            $qb->leftJoin('community.fields', 'sort_name_fields', Join::WITH, 'sort_name_fields.name = :name')
                ->setParameter('name', 'name')
                ->addOrderBy('sort_name_fields.stringVal', SortDirection::Ascending)
            ;
        });
    }
}
