<?php

declare(strict_types=1);

namespace App\Field\Infrastructure\Doctrine;

use App\Agent\Domain\Model\Agent;
use App\Field\Domain\Enum\FieldCommunity;
use App\Field\Domain\Enum\FieldPlace;
use App\Field\Domain\Model\Field;
use App\FieldHolder\Community\Application\CommunitySearchIndexer;
use App\FieldHolder\Community\Domain\Model\Community;
use App\FieldHolder\Place\Application\PlaceSearchIndexer;
use App\FieldHolder\Place\Domain\Model\Place;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * Reindexes the communities whose searchable fields were created, updated or removed, including
 * new communities. Same for the places, during the synchro too.
 *
 * They are collected during the flush and indexed in postFlush, all at once. A plain flush has
 * committed its transaction by then, so a failed write never reaches the index; inside an explicit
 * transaction, postFlush runs before the final commit.
 * The index is a copy of the database: when indexing fails, the error is logged and the write is kept
 * (app:index:communities and app:index:places rebuild the indexes).
 */
#[AsEntityListener(event: Events::postPersist, method: 'onFieldChange', entity: Field::class)]
#[AsEntityListener(event: Events::postUpdate, method: 'onFieldChange', entity: Field::class)]
#[AsEntityListener(event: Events::postRemove, method: 'onFieldChange', entity: Field::class)]
#[AsDoctrineListener(event: Events::postFlush)]
final class DoctrineFieldListener implements ResetInterface
{
    private const array INDEXED_FIELDS = [
        FieldCommunity::TYPE->value,
        FieldCommunity::NAME->value,
        FieldCommunity::PARENT_COMMUNITY_ID->value,
        FieldCommunity::STATE->value,
    ];

    private const array INDEXED_PLACE_FIELDS = [
        FieldPlace::LATITUDE->value,
        FieldPlace::LONGITUDE->value,
        FieldPlace::STATE->value,
        FieldPlace::PARENT_COMMUNITIES->value,
    ];

    /** @var array<int, Community> Keyed by object id to index each community once */
    private array $communitiesToIndex = [];

    /** @var array<int, Place> Keyed by object id to index each place once */
    private array $placesToIndex = [];

    public function __construct(
        private readonly string $synchroSecretKey,
        private readonly Security $security,
        private readonly CommunitySearchIndexer $indexer,
        private readonly PlaceSearchIndexer $placeIndexer,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function onFieldChange(Field $field): void
    {
        if ($field->place instanceof Place && in_array($field->name, self::INDEXED_PLACE_FIELDS, true)) {
            $this->placesToIndex[spl_object_id($field->place)] = $field->place;
        }

        $user = $this->security->getUser();
        // We do not index communities during bulk synchronization from wikidata
        if ($user instanceof Agent && $user->apiKey === $this->synchroSecretKey) {
            return;
        }

        if (!$field->community instanceof Community || !in_array($field->name, self::INDEXED_FIELDS, true)) {
            return;
        }

        $this->communitiesToIndex[spl_object_id($field->community)] = $field->community;
    }

    public function postFlush(): void
    {
        $communities = $this->communitiesToIndex;
        $places = $this->placesToIndex;
        $this->reset();

        if ([] !== $places) {
            $this->index(fn () => $this->placeIndexer->index(...array_values($places)), 'places', $places);
        }
        if ([] !== $communities) {
            $this->index(fn () => $this->indexer->index(...array_values($communities)), 'communities', $communities);
        }
    }

    /**
     * @param array<Community|Place> $holders
     */
    private function index(callable $index, string $holderType, array $holders): void
    {
        try {
            $index();
        } catch (Throwable $e) {
            // Whatever the failure, the data is already written: reporting an error would wrongly tell it wasn't
            $this->logger->error('Could not index {type} {ids}: {message}', [
                'type' => $holderType,
                'ids' => implode(', ', array_map(static fn (Community|Place $holder): string => (string) $holder->id?->toString(), $holders)),
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);
        }
    }

    /**
     * Forgets the communities and the places of a flush that failed, so that they don't leak into the next request
     * of a long-running worker.
     */
    public function reset(): void
    {
        $this->communitiesToIndex = [];
        $this->placesToIndex = [];
    }
}
