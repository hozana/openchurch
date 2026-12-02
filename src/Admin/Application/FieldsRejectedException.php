<?php

declare(strict_types=1);

namespace App\Admin\Application;

use RuntimeException;

/**
 * The values an admin gave to the fields of a parish or of a place were rejected: nothing was written.
 */
final class FieldsRejectedException extends RuntimeException
{
    /**
     * @param list<string> $errors
     */
    public function __construct(
        public readonly array $errors,
    ) {
        parent::__construct(implode(' ', $errors));
    }
}
