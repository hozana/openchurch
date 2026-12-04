<?php

declare(strict_types=1);

namespace App\Admin\Domain\Service;

use App\Admin\Domain\Exception\AddressesUnavailableException;
use App\Admin\Domain\Model\Address;

interface AddressSearchInterface
{
    /**
     * The addresses and the named places matching the text, the best first.
     *
     * @return list<Address>
     *
     * @throws AddressesUnavailableException
     */
    public function search(string $text, int $limit): array;
}
