<?php

declare(strict_types=1);

namespace App\Admin\Domain\Model;

/**
 * A French commune, or a municipal arrondissement of Paris, Lyon or Marseille.
 */
final readonly class Commune
{
    private const int LABEL_ZIPCODES = 3;

    /**
     * @param string       $code     the INSEE code
     * @param list<string> $zipcodes
     */
    public function __construct(
        public string $code,
        public string $name,
        public array $zipcodes,
        public float $latitude,
        public float $longitude,
        public int $population,
    ) {
    }

    /**
     * The name and the zip codes, which tell apart the homonym communes: "Lyon (69001, 69002, 69003…)".
     */
    public function label(): string
    {
        if ([] === $this->zipcodes) {
            return $this->name;
        }

        $zipcodes = implode(', ', array_slice($this->zipcodes, 0, self::LABEL_ZIPCODES));

        return sprintf('%s (%s%s)', $this->name, $zipcodes, count($this->zipcodes) > self::LABEL_ZIPCODES ? '…' : '');
    }
}
