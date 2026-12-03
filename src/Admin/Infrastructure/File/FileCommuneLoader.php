<?php

declare(strict_types=1);

namespace App\Admin\Infrastructure\File;

use App\Admin\Domain\Exception\CommunesUnavailableException;
use App\Admin\Domain\Model\Commune;
use App\Admin\Domain\Service\CommuneLoaderInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\String\u;

/**
 * The communes of geo.api.gouv.fr, downloaded once into a PHP file that opcache keeps in memory: delete it to refresh
 * them.
 *
 * @phpstan-type CompiledCommune array{code: string, name: string, normalizedName: string, zipcodes: list<string>, latitude: float, longitude: float, population: int}
 */
final class FileCommuneLoader implements CommuneLoaderInterface
{
    public const string DOWNLOAD_URL = 'https://geo.api.gouv.fr/communes?type=commune-actuelle,arrondissement-municipal&fields=code,nom,codesPostaux,centre,population&format=json';

    /** @var array<int|string, CompiledCommune>|null by code, the most populated first */
    private ?array $communes = null;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly Filesystem $filesystem,
        #[Autowire('%kernel.project_dir%/var/cache/communes.php')]
        private readonly string $path,
    ) {
    }

    public function search(string $text, int $limit): array
    {
        $text = self::normalize($text);
        if ('' === $text) {
            return [];
        }

        $matches = [];
        foreach ($this->communes() as $commune) {
            if (count($matches) >= $limit) {
                break;
            }
            if (str_starts_with($commune['normalizedName'], $text) || array_any($commune['zipcodes'], static fn (string $zipcode): bool => str_starts_with($zipcode, $text))) {
                $matches[] = self::toCommune($commune);
            }
        }

        return $matches;
    }

    public function ofCode(string $code): ?Commune
    {
        $commune = $this->communes()[$code] ?? null;

        return null === $commune ? null : self::toCommune($commune);
    }

    /**
     * "Saint-Étienne" gives "saint etienne".
     */
    private static function normalize(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', u($text)->ascii()->lower()->toString()));
    }

    /**
     * @return array<int|string, CompiledCommune> by code, the most populated first
     */
    private function communes(): array
    {
        if (null === $this->communes) {
            if (!is_readable($this->path)) {
                $this->download();
            }

            /** @var array<int|string, CompiledCommune> $communes */
            $communes = require $this->path;
            $this->communes = $communes;
        }

        return $this->communes;
    }

    private function download(): void
    {
        try {
            $communes = [];
            foreach ($this->httpClient->request('GET', self::DOWNLOAD_URL, ['timeout' => 120])->toArray() as $commune) {
                $commune = is_array($commune) ? self::fromGeoApi($commune) : null;
                if (null !== $commune) {
                    $communes[$commune['code']] = $commune;
                }
            }
            uasort($communes, static fn (array $a, array $b): int => $b['population'] <=> $a['population']);

            // Written through a temporary file: a failed download leaves no partial file
            $this->filesystem->dumpFile($this->path, '<?php return '.var_export($communes, true).';');
        } catch (ExceptionInterface|IOException $e) {
            throw new CommunesUnavailableException(sprintf('Could not download the communes: %s', $e->getMessage()), previous: $e);
        }
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($this->path, true);
        }
    }

    /**
     * @param array<mixed> $commune a commune of geo.api.gouv.fr
     *
     * @return ?CompiledCommune
     */
    private static function fromGeoApi(array $commune): ?array
    {
        $code = $commune['code'] ?? null;
        $name = $commune['nom'] ?? null;
        $centre = $commune['centre'] ?? null;
        // GeoJSON points are [longitude, latitude]
        [$longitude, $latitude] = is_array($centre) && is_array($centre['coordinates'] ?? null) ? $centre['coordinates'] + [null, null] : [null, null];
        if (!is_string($code) || !is_string($name) || !is_numeric($latitude) || !is_numeric($longitude)) {
            return null;
        }

        $zipcodes = $commune['codesPostaux'] ?? [];
        $population = $commune['population'] ?? 0;

        return [
            'code' => $code,
            'name' => $name,
            'normalizedName' => self::normalize($name),
            'zipcodes' => is_array($zipcodes) ? array_values(array_filter($zipcodes, is_string(...))) : [],
            'latitude' => (float) $latitude,
            'longitude' => (float) $longitude,
            'population' => is_int($population) ? $population : 0,
        ];
    }

    /**
     * @param CompiledCommune $commune
     */
    private static function toCommune(array $commune): Commune
    {
        return new Commune($commune['code'], $commune['name'], $commune['zipcodes'], $commune['latitude'], $commune['longitude']);
    }
}
