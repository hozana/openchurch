<?php

declare(strict_types=1);

namespace App\Admin\Domain\Model;

final readonly class Address
{
    /**
     * @param ?string $street the number and the street, or the locality: none for a named place
     */
    public function __construct(
        public string $label,
        public float $latitude,
        public float $longitude,
        public ?string $street,
        public ?string $zipcode,
        public ?string $city,
    ) {
    }
}
