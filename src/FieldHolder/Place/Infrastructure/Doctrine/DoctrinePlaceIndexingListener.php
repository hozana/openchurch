<?php

declare(strict_types=1);

namespace App\FieldHolder\Place\Infrastructure\Doctrine;

use App\Field\Domain\Enum\FieldCommunity;
use App\Field\Domain\Enum\FieldPlace;
use App\Field\Domain\Model\Field;
use App\FieldHolder\Community\Domain\Model\Community;
use App\FieldHolder\Place\Application\PlaceSearchIndexer;
use App\FieldHolder\Place\Domain\Model\Place;
use App\FieldHolder\Place\Domain\Repository\PlaceRepositoryInterface;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * Reindexes the places whose indexed fields were created, updated or removed, whoever the agent: the synchro
 * included, since the places index is only fed this way. A community which becomes a parish, or stops being
 * one, reindexes the places attached to it.
 *
 * Places are collected during the flush and indexed in postFlush, all at once. A plain flush has committed its
 * transaction by then, so a failed write never reaches the index; inside an explicit transaction, postFlush runs
 * before the final commit.
 * The index is a copy of the database: when indexing fails, the error is logged and the write is kept
 * (app:index:places rebuilds the index).
 */
#[AsEntityListener(event: Events::postPersist, method: 'onFieldChange', entity: Field::class)]
#[AsEntityListener(event: Events::postUpdate, method: 'onFieldChange', entity: Field::class)]
#[AsEntityListener(event: Events::postRemove, method: 'onFieldChange', entity: Field::class)]
#[AsDoctrineListener(event: Events::postFlush)]
final class DoctrinePlaceIndexingListener implements ResetInterface
{
    private const array INDEXED_FIELDS = [
        FieldPlace::NAME->value,
        FieldPlace::TYPE->value,
        FieldPlace::LATITUDE->value,
        FieldPlace::LONGITUDE->value,
        FieldPlace::STATE->value,
        FieldPlace::PARENT_COMMUNITIES->value,
    ];

    /** @var array<int, Place> Keyed by object id to index each place once */
    private array $placesToIndex = [];

    /** @var array<string, Uuid> The communities whose type changed, keyed by id */
    private array $retypedCommunities = [];

    public function __construct(
        private readonly PlaceSearchIndexer $indexer,
        private readonly PlaceRepositoryInterface $placeRepo,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function onFieldChange(Field $field): void
    {
        if ($field->place instanceof Place && in_array($field->name, self::INDEXED_FIELDS, true)) {
            $this->placesToIndex[spl_object_id($field->place)] = $field->place;
        }

        if ($field->community instanceof Community && FieldCommunity::TYPE->value === $field->name && $field->community->id instanceof Uuid) {
            $this->retypedCommunities[$field->community->id->toString()] = $field->community->id;
        }
    }

    public function postFlush(): void
    {
        $places = $this->placesToIndex;
        $retypedCommunities = $this->retypedCommunities;
        $this->reset();
        if ([] === $places && [] === $retypedCommunities) {
            return;
        }

        try {
            if ([] !== $retypedCommunities) {
                foreach ($this->placeRepo->addSelectField()->addSelectParentCommunities()->withParentCommunityIds(array_values($retypedCommunities)) as $place) {
                    $places[spl_object_id($place)] = $place;
                }
            }

            $this->indexer->index(...array_values($places));
        } catch (Throwable $e) {
            // Whatever the failure, the data is already written: reporting an error would wrongly tell it wasn't
            $this->logger->error('Could not index places {ids}: {message}', [
                'ids' => implode(', ', array_map(static fn (Place $place): string => $place->id?->toString() ?? '?', $places)),
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);
        }
    }

    /**
     * Forgets the places of a flush that failed, so that they don't leak into the next request of a long-running
     * worker.
     */
    public function reset(): void
    {
        $this->placesToIndex = [];
        $this->retypedCommunities = [];
    }
}
