<?php

declare(strict_types=1);

namespace App\FieldHolder\Place\Infrastructure\Symfony;

use App\FieldHolder\Community\Domain\Service\SearchHelperInterface;
use App\FieldHolder\Community\Infrastructure\ElasticSearch\BulkIndexException;
use App\FieldHolder\Place\Application\PlaceSearchIndexer;
use App\FieldHolder\Place\Domain\Repository\PlaceRepositoryInterface;
use App\Shared\Domain\Enum\SearchIndex;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Rebuilds the places index from the database: to initialize it, or after a change of its mapping.
 */
#[AsCommand('app:index:places', 'Rebuilds the index of the located places')]
final class IndexPlacesCommand extends Command
{
    private const int BULK_SIZE = 500;

    public function __construct(
        private readonly SearchHelperInterface $searchHelper,
        private readonly PlaceRepositoryInterface $placeRepo,
        private readonly PlaceSearchIndexer $indexer,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln(sprintf('Recreating the %s index...', SearchIndex::PLACE->value));
        $this->searchHelper->deleteIndex(SearchIndex::PLACE);
        // A place written meanwhile may have created it already
        $this->searchHelper->ensureIndex(SearchIndex::PLACE);

        // The indexer keeps the places which can be found by position
        $pageCount = ceil($this->placeRepo->count() / self::BULK_SIZE);
        $succeeded = true;
        for ($page = 1;; ++$page) {
            $output->writeln(sprintf('Indexing places %s/%s', $page, $pageCount));
            $places = $this->placeRepo
                ->addSelectField()
                ->addSelectParentCommunities()
                ->sortById()
                ->withPagination($page, self::BULK_SIZE)
            ;
            $candidates = iterator_to_array($places, false);
            $succeeded = $this->write($this->indexer->documents($candidates), $output) && $succeeded;

            if (count($candidates) < self::BULK_SIZE) {
                break; // the last page
            }

            $places->clear();
        }

        return $succeeded ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * A rejected batch doesn't stop the indexing: the other ones are still worth indexing.
     *
     * @param array<string, array<string, mixed>> $documents indexed by id
     */
    private function write(array $documents, OutputInterface $output): bool
    {
        try {
            $this->searchHelper->bulkIndex(SearchIndex::PLACE, array_keys($documents), array_values($documents));

            return true;
        } catch (BulkIndexException $e) {
            $output->writeln(sprintf('<error>%s</error>', $e->getMessage()));

            return false;
        }
    }
}
