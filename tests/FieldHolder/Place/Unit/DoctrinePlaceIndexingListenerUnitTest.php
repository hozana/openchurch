<?php

declare(strict_types=1);

namespace App\Tests\FieldHolder\Place\Unit;

use App\Field\Domain\Enum\FieldCommunity;
use App\Field\Domain\Enum\FieldPlace;
use App\Field\Domain\Model\Field;
use App\FieldHolder\Community\Domain\Model\Community;
use App\FieldHolder\Community\Domain\Repository\CommunityRepositoryInterface;
use App\FieldHolder\Community\Domain\Service\SearchHelperInterface;
use App\FieldHolder\Place\Application\PlaceSearchIndexer;
use App\FieldHolder\Place\Domain\Model\Place;
use App\FieldHolder\Place\Domain\Repository\PlaceRepositoryInterface;
use App\FieldHolder\Place\Infrastructure\Doctrine\DoctrinePlaceIndexingListener;
use App\Shared\Domain\Enum\SearchIndex;
use ArrayIterator;
use Elastic\Elasticsearch\Exception\ClientResponseException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Uid\Uuid;
use Throwable;

final class DoctrinePlaceIndexingListenerUnitTest extends TestCase
{
    /**
     * @dataProvider failureProvider
     */
    public function testIndexingFailuresAreLoggedInsteadOfFailingTheWrite(Throwable $failure): void
    {
        $place = $this->place();
        $this->field($place, FieldPlace::LATITUDE, 45.76);
        $this->field($place, FieldPlace::LONGITUDE, 4.83);
        $searchHelper = $this->createMock(SearchHelperInterface::class);
        // The current documents are written before the former ones are deleted: the place stays in the index
        $calls = [];
        $searchHelper->method('bulkWrite')->willReturnCallback(static function (array $documents) use (&$calls): void {
            $calls[] = ['bulkWrite', array_column($documents, 'id')];
        });
        $searchHelper->method('deleteByQuery')->willReturnCallback(static function () use (&$calls, $failure): never {
            $calls[] = ['deleteByQuery'];

            throw $failure;
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            'Could not index places {ids}: {message}',
            self::callback(static fn (array $context): bool => $context['ids'] === (string) $place->id && $context['exception'] === $failure),
        );
        $listener = $this->listener($searchHelper, $logger);

        $listener->onFieldChange($this->field($place, FieldPlace::NAME));
        $listener->postFlush();

        self::assertSame([['bulkWrite', [(string) $place->id]], ['deleteByQuery']], $calls);
    }

    /**
     * @return iterable<string, array{Throwable}>
     */
    public static function failureProvider(): iterable
    {
        yield 'Elasticsearch down' => [new ClientResponseException('Elasticsearch is down')];
        yield 'any other failure' => [new RuntimeException('Unexpected')];
    }

    public function testEachFlushOnlyIndexesItsOwnPlaces(): void
    {
        $first = $this->place();
        $second = $this->place();
        $indexed = [];
        $listener = $this->listener($this->recordingSearchHelper($indexed), $this->createStub(LoggerInterface::class));

        // Both fields of the place are indexed once
        $listener->onFieldChange($this->field($first, FieldPlace::NAME));
        $listener->onFieldChange($this->field($first, FieldPlace::LATITUDE));
        $listener->postFlush();
        $listener->onFieldChange($this->field($second, FieldPlace::NAME));
        $listener->postFlush();
        // Nothing left to index
        $listener->postFlush();

        self::assertSame([[(string) $first->id], [(string) $second->id]], $indexed);
    }

    public function testThePlacesOfARetypedCommunityAreIndexedWithTheWrittenOnes(): void
    {
        $written = $this->place();
        $attached = $this->place();
        $community = new Community();
        $community->id = Uuid::v7();
        $type = new Field();
        $type->name = FieldCommunity::TYPE->value;
        $community->addField($type);

        $placeRepo = $this->createMock(PlaceRepositoryInterface::class);
        $placeRepo->method('addSelectField')->willReturnSelf();
        $placeRepo->method('addSelectParentCommunities')->willReturnSelf();
        $placeRepo->expects(self::once())->method('withParentCommunityIds')->with([$community->id])->willReturnSelf();
        // The written place is attached to the community too: it is indexed once
        $placeRepo->method('getIterator')->willReturn(new ArrayIterator([$attached, $written]));
        $indexed = [];
        $listener = $this->listener($this->recordingSearchHelper($indexed), $this->createStub(LoggerInterface::class), $placeRepo);

        $listener->onFieldChange($this->field($written, FieldPlace::NAME));
        $listener->onFieldChange($type);
        $listener->postFlush();

        self::assertSame([[(string) $written->id, (string) $attached->id]], $indexed);
    }

    /**
     * @param list<list<string>> $indexed the ids of the places of each indexing
     */
    private function recordingSearchHelper(array &$indexed): SearchHelperInterface
    {
        $searchHelper = $this->createMock(SearchHelperInterface::class);
        $searchHelper->method('deleteByQuery')->willReturnCallback(static function (SearchIndex $index, array $query) use (&$indexed): void {
            $indexed[] = $query['bool']['filter'][0]['terms']['placeId'];
        });

        return $searchHelper;
    }

    public function testTheFieldsWhichAreNotIndexedAreIgnored(): void
    {
        $searchHelper = $this->createMock(SearchHelperInterface::class);
        $searchHelper->expects(self::never())->method('deleteByQuery');
        $searchHelper->expects(self::never())->method('bulkWrite');
        $listener = $this->listener($searchHelper, $this->createStub(LoggerInterface::class));

        $listener->onFieldChange($this->field($this->place(), FieldPlace::WEBSITE));
        $listener->postFlush();
    }

    public function testAFailedFlushDoesNotLeakIntoTheNextOne(): void
    {
        $searchHelper = $this->createMock(SearchHelperInterface::class);
        $searchHelper->expects(self::never())->method('deleteByQuery');
        $listener = $this->listener($searchHelper, $this->createStub(LoggerInterface::class));

        $listener->onFieldChange($this->field($this->place(), FieldPlace::NAME));
        $listener->reset();
        $listener->postFlush();
    }

    private function listener(SearchHelperInterface $searchHelper, LoggerInterface $logger, ?PlaceRepositoryInterface $placeRepo = null): DoctrinePlaceIndexingListener
    {
        return new DoctrinePlaceIndexingListener(
            new PlaceSearchIndexer($searchHelper, $this->createStub(CommunityRepositoryInterface::class)),
            $placeRepo ?? $this->createStub(PlaceRepositoryInterface::class),
            $logger,
        );
    }

    private function place(): Place
    {
        $place = new Place();
        $place->id = Uuid::v7();

        return $place;
    }

    private function field(Place $place, FieldPlace $name, ?float $value = null): Field
    {
        $field = new Field();
        $field->name = $name->value;
        $field->floatVal = $value;
        $field->reliability = 'high';
        $field->engine = 'human';
        $place->addField($field);

        return $field;
    }
}
