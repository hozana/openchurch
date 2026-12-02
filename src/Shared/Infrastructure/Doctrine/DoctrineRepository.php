<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine;

use App\Shared\Domain\Repository\PaginatorInterface;
use App\Shared\Domain\Repository\RepositoryInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Iterator;
use Webmozart\Assert\Assert;

/**
 * @template T of object
 *
 * @implements RepositoryInterface<T>
 */
abstract class DoctrineRepository implements RepositoryInterface
{
    private ?int $page = null;

    private ?int $itemsPerPage = null;

    private QueryBuilder $queryBuilder;

    /**
     * @param class-string<T> $entityClass
     */
    public function __construct(
        protected EntityManagerInterface $em,
        string $entityClass,
        string $alias,
    ) {
        $this->queryBuilder = $this->em->createQueryBuilder()
            ->select($alias)
            ->from($entityClass, $alias)
        ;
    }

    protected function join(string $from, string $to, string $alias): static
    {
        $cloned = clone $this;
        $cloned->queryBuilder->leftJoin("{$from}.{$to}", $alias);

        return $cloned;
    }

    protected function addSelect(string $alias): static
    {
        $cloned = clone $this;
        $cloned->queryBuilder->addSelect($alias);

        return $cloned;
    }

    public function getIterator(): Iterator
    {
        if (($paginator = $this->paginator()) instanceof PaginatorInterface) {
            yield from $paginator;

            return;
        }

        /** @var list<T> $results */
        $results = $this->queryBuilder->getQuery()->getResult();

        yield from $results;
    }

    public function count(): int
    {
        $paginator = $this->paginator() ?? new Paginator(clone $this->queryBuilder);

        return count($paginator);
    }

    public function paginator(): ?PaginatorInterface
    {
        if (null === $this->page || null === $this->itemsPerPage) {
            return null;
        }

        $firstResult = ($this->page - 1) * $this->itemsPerPage;
        $maxResults = $this->itemsPerPage;

        $repository = $this->filter(static function (QueryBuilder $qb) use ($firstResult, $maxResults) {
            $qb->setFirstResult($firstResult)->setMaxResults($maxResults);
        });

        /** @var Paginator<T> $paginator */
        $paginator = new Paginator($repository->queryBuilder->getQuery());

        return new DoctrinePaginator($paginator);
    }

    public function withoutPagination(): static
    {
        $cloned = clone $this;
        $cloned->page = null;
        $cloned->itemsPerPage = null;

        return $cloned;
    }

    public function withPagination(int $page, int $itemsPerPage): static
    {
        Assert::positiveInteger($page);
        Assert::positiveInteger($itemsPerPage);

        $cloned = clone $this;
        $cloned->page = $page;
        $cloned->itemsPerPage = $itemsPerPage;

        return $cloned;
    }

    protected function filter(callable $filter): static
    {
        $cloned = clone $this;
        $filter($cloned->queryBuilder);

        return $cloned;
    }

    protected function sort(callable $sort): static
    {
        $cloned = clone $this;
        $sort($cloned->queryBuilder);

        return $cloned;
    }

    protected function query(): QueryBuilder
    {
        return clone $this->queryBuilder;
    }

    protected function __clone()
    {
        $this->queryBuilder = clone $this->queryBuilder;
    }

    public function clear(): void
    {
        $this->em->clear();
    }

    public function detach(object $entity): void
    {
        $this->em->detach($entity);
    }

    public function remove(object $entity): void
    {
        $this->em->remove($entity);
    }

    /**
     * @return Collection<int, T>
     */
    public function asCollection(): Collection
    {
        /** @var array<int, T> $elements */
        $elements = $this->queryBuilder->getQuery()->getResult();

        return new ArrayCollection($elements);
    }

    public function getDQL(): string
    {
        return $this->queryBuilder->getDQL();
    }
}
