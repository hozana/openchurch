<?php

declare(strict_types=1);

namespace App\Admin\Domain\Service;

use App\Admin\Domain\Exception\CommunesUnavailableException;
use App\Admin\Domain\Model\Commune;

interface CommuneDirectoryInterface
{
    /**
     * The communes whose name or one of whose zip codes starts with the text, the most likely first.
     *
     * @return list<Commune>
     *
     * @throws CommunesUnavailableException
     */
    public function search(string $text, int $limit): array;

    /**
     * @param string $code the INSEE code
     *
     * @throws CommunesUnavailableException
     */
    public function ofCode(string $code): ?Commune;
}
