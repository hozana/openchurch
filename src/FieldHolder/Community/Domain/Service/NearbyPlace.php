<?php

declare(strict_types=1);

namespace App\FieldHolder\Community\Domain\Service;

final readonly class NearbyPlace
{
    public function __construct(
        public string $placeId,
        /** @var list<string> */
        public array $parishIds,
        /** In km */
        public float $distance,
    ) {
    }
}
