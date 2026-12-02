<?php

declare(strict_types=1);

namespace App\Tests\FieldHolder\Community\Unit;

use App\FieldHolder\Community\Application\NearbyParishSearch;
use App\FieldHolder\Community\Domain\Repository\CommunityRepositoryInterface;
use App\FieldHolder\Community\Domain\Service\NearbyParish;
use App\FieldHolder\Community\Domain\Service\SearchServiceInterface;
use ArrayIterator;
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

    private function search(int $found, LoggerInterface $logger): NearbyParishSearch
    {
        $searchService = $this->createStub(SearchServiceInterface::class);
        $searchService->method('searchNearestParishes')->willReturn(array_map(
            static fn (int $i): NearbyParish => new NearbyParish(Uuid::v7()->toString(), $i / 100),
            range(1, $found),
        ));
        $communityRepo = $this->createStub(CommunityRepositoryInterface::class);
        $communityRepo->method('ofIds')->willReturnSelf();
        $communityRepo->method('withType')->willReturnSelf();
        $communityRepo->method('withActive')->willReturnSelf();
        $communityRepo->method('getIterator')->willReturn(new ArrayIterator([]));

        return new NearbyParishSearch($searchService, $communityRepo, $logger);
    }
}
