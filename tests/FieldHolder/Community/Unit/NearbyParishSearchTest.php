<?php

declare(strict_types=1);

namespace App\Tests\FieldHolder\Community\Unit;

use App\FieldHolder\Community\Application\NearbyParishSearch;
use App\FieldHolder\Community\Domain\Repository\CommunityRepositoryInterface;
use App\FieldHolder\Community\Domain\Service\NearbyParish;
use App\FieldHolder\Community\Domain\Service\SearchServiceInterface;
use ArrayIterator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

final class NearbyParishSearchTest extends TestCase
{
    public function testReachingTheBoundIsLoggedWithoutThePosition(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            self::stringContains('reached its bound'),
            ['radius' => 25.0, 'max' => NearbyParishSearch::MAX_NEARBY_PARISHES],
        );

        $this->search(NearbyParishSearch::MAX_NEARBY_PARISHES, $logger)->search('45.7578,4.8320', '25', []);
    }

    public function testBelowTheBoundNothingIsLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');

        $this->search(NearbyParishSearch::MAX_NEARBY_PARISHES - 1, $logger)->search('45.7578,4.8320', null, []);
    }

    /**
     * find() is called with a valid radius: an invalid one is a bug.
     *
     * @dataProvider invalidRadii
     */
    public function testFindRefusesAnInvalidRadius(float $radius): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The radius must be greater than 0 and up to 50 km');

        $this->search(0, $this->createStub(LoggerInterface::class))->find(45.7578, 4.8320, $radius, []);
    }

    /**
     * @return iterable<string, array{float}>
     */
    public static function invalidRadii(): iterable
    {
        yield 'zero' => [0.0];
        yield 'negative' => [-1.0];
        yield 'beyond the maximum' => [NearbyParishSearch::MAX_RADIUS + 0.1];
    }

    public function testFindAcceptsTheMaximumRadius(): void
    {
        self::assertSame([], $this->search(0, $this->createStub(LoggerInterface::class))->find(45.7578, 4.8320, NearbyParishSearch::MAX_RADIUS, []));
    }

    private function search(int $found, LoggerInterface $logger): NearbyParishSearch
    {
        $searchService = $this->createStub(SearchServiceInterface::class);
        $searchService->method('searchNearestParishes')->willReturn(array_map(
            static fn (int $i): NearbyParish => new NearbyParish(Uuid::v7()->toString(), $i / 100),
            $found > 0 ? range(1, $found) : [],
        ));
        $communityRepo = $this->createStub(CommunityRepositoryInterface::class);
        $communityRepo->method('ofIds')->willReturnSelf();
        $communityRepo->method('withType')->willReturnSelf();
        $communityRepo->method('withActive')->willReturnSelf();
        $communityRepo->method('getIterator')->willReturn(new ArrayIterator([]));

        return new NearbyParishSearch($searchService, $communityRepo, $logger);
    }
}
