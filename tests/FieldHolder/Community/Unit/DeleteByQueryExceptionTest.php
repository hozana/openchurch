<?php

declare(strict_types=1);

namespace App\Tests\FieldHolder\Community\Unit;

use App\FieldHolder\Community\Infrastructure\ElasticSearch\DeleteByQueryException;
use PHPUnit\Framework\TestCase;

final class DeleteByQueryExceptionTest extends TestCase
{
    public function testTheReasonsOfTheFailuresAreReported(): void
    {
        $exception = DeleteByQueryException::fromResponse(['timed_out' => false, 'failures' => [
            // A failed deletion
            ['index' => 'places', 'id' => 'place', 'cause' => ['type' => 'version_conflict_engine_exception', 'reason' => 'version conflict']],
            // A failed search of the documents to delete
            ['shard' => 0, 'index' => 'places', 'reason' => ['type' => 'query_shard_exception', 'reason' => 'failed to create query']],
            ['unexpected' => 'shape'],
        ]]);

        self::assertSame('Delete by query failed: version conflict; failed to create query; unknown reason', $exception->getMessage());
    }

    public function testATimeoutIsReported(): void
    {
        self::assertSame('Delete by query failed: timed out', DeleteByQueryException::fromResponse(['timed_out' => true, 'failures' => []])->getMessage());
    }
}
