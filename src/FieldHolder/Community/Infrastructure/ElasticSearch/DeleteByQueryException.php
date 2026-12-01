<?php

declare(strict_types=1);

namespace App\FieldHolder\Community\Infrastructure\ElasticSearch;

use Elastic\Elasticsearch\Exception\ElasticsearchException;
use RuntimeException;

final class DeleteByQueryException extends RuntimeException implements ElasticsearchException
{
    /**
     * @param array<mixed> $response
     */
    public static function fromResponse(array $response): self
    {
        $reasons = [];
        foreach (is_array($response['failures'] ?? null) ? $response['failures'] : [] as $failure) {
            // Bulk failures hold a cause, search failures a reason
            $cause = is_array($failure) ? $failure['cause'] ?? $failure['reason'] ?? null : null;
            $reasons[] = is_array($cause) && is_string($cause['reason'] ?? null) ? $cause['reason'] : 'unknown reason';
        }
        if (true === ($response['timed_out'] ?? false)) {
            $reasons[] = 'timed out';
        }

        return new self(sprintf('Delete by query failed: %s', implode('; ', array_slice($reasons, 0, 5))));
    }
}
