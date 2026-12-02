<?php

declare(strict_types=1);

namespace App\Admin\Domain\Exception;

use RuntimeException;

/**
 * The list of the communes could neither be read nor downloaded.
 */
final class CommunesUnavailableException extends RuntimeException
{
}
