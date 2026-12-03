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

#[AsCommand('app:index:places')]
class IndexPlacesCommand extends Command
{
    private const int BULK_SIZE = 100;

    public function __construct(
        private readonly SearchHelperInterface $elasticHelper,
        private readonly PlaceRepositoryInterface $placeRepo,
        private readonly PlaceSearchIndexer $indexer,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln(sprintf('Deleting %s index...', SearchIndex::PLACE->value));
        $this->elasticHelper->deleteIndex(SearchIndex::PLACE);

        $output->writeln(sprintf('Creating %s index...', SearchIndex::PLACE->value));
        $this->elasticHelper->createIndex(SearchIndex::PLACE);
        $this->elasticHelper->putMapping(SearchIndex::PLACE);

        $output->writeln('Indexing places...');
        // By ids: a page of a query which loads the fields scans all of them
        $batches = array_chunk($this->placeRepo->ids(), self::BULK_SIZE);
        $succeeded = true;
        foreach ($batches as $i => $ids) {
            $output->writeln(sprintf('iteration %s/%s', $i + 1, count($batches)));
            $places = $this->placeRepo->addSelectField()->addSelectParentCommunities()->ofIds($ids);
            $succeeded = $this->write($this->indexer->documents($places), $output) && $succeeded;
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
            $this->elasticHelper->bulkIndex(SearchIndex::PLACE, array_keys($documents), array_values($documents));

            return true;
        } catch (BulkIndexException $e) {
            $output->writeln(sprintf('<error>%s</error>', $e->getMessage()));

            return false;
        }
    }
}
