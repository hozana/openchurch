<?php

declare(strict_types=1);

namespace App\Admin\Infrastructure\File;

use App\Admin\Domain\Exception\CommunesUnavailableException;
use App\Admin\Domain\Model\Commune;
use App\Admin\Domain\Service\CommuneDirectoryInterface;
use JsonException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockExceptionInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\String\u;

/**
 * The communes of geo.api.gouv.fr, with their arrondissements: downloaded once into a local file, since their
 * positions are stable and their list only changes a little each 1st of January (delete the file to refresh it).
 *
 * The file holds a row per commune: [code, name, zip codes, latitude, longitude, population, normalized name]. The
 * search compares the normalized names to the normalized text. Rows rather than objects halve the memory it takes.
 * The version in the name of the file changes with its layout, so that a new layout downloads the communes again.
 *
 * @phpstan-type Row array{string, string, list<string>, float, float, int, string}
 */
final class GeoApiCommuneDirectory implements CommuneDirectoryInterface
{
    public const string DOWNLOAD_URL = 'https://geo.api.gouv.fr/communes?type=commune-actuelle,arrondissement-municipal&fields=code,nom,codesPostaux,centre,population&format=json';

    private const int DOWNLOAD_TIMEOUT = 120;

    /** In seconds: beyond the download timeout */
    private const int DOWNLOAD_LOCK_TTL = 300;

    /** Abbreviations which are often typed instead of the words of the names */
    private const array ABBREVIATIONS = ['st' => 'saint', 'ste' => 'sainte'];

    // The columns of a row
    private const int CODE = 0;

    private const int NAME = 1;

    private const int ZIPCODES = 2;

    private const int POPULATION = 5;

    private const int KEY = 6;

    /** @var list<Row>|null */
    private ?array $communes = null;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly Filesystem $filesystem,
        private readonly LockFactory $lockFactory,
        #[Autowire('%kernel.project_dir%/var/cache/communes.v1.json')]
        private readonly string $path,
    ) {
    }

    public function search(string $text, int $limit): array
    {
        $key = self::normalize($text);
        if ('' === $key || $limit <= 0) {
            return [];
        }

        $zipcode = str_replace(' ', '', $key);
        $byZipcode = ctype_digit($zipcode);
        $matches = [];
        foreach ($this->communes() as $commune) {
            $rank = $byZipcode ? self::zipcodeRank($commune[self::ZIPCODES], $zipcode) : self::nameRank($commune[self::KEY], $key);
            if (null !== $rank) {
                $matches[] = ['rank' => $rank, 'commune' => $commune];
            }
        }

        // The best matches first, then the most populated communes, then by name
        usort($matches, static fn (array $a, array $b): int => [$a['rank'], $b['commune'][self::POPULATION], $a['commune'][self::NAME]]
            <=> [$b['rank'], $a['commune'][self::POPULATION], $b['commune'][self::NAME]]);

        return array_map(
            static fn (array $match): Commune => self::toCommune($match['commune']),
            array_slice($matches, 0, $limit),
        );
    }

    public function ofCode(string $code): ?Commune
    {
        foreach ($this->communes() as $commune) {
            if ($commune[self::CODE] === $code) {
                return self::toCommune($commune);
            }
        }

        return null;
    }

    /**
     * Lowercase ascii words, the abbreviations spelled out: "Saint-Étienne" and "st etienne" give "saint etienne".
     */
    public static function normalize(string $text): string
    {
        $words = preg_split('/[^a-z0-9]+/', u($text)->ascii()->lower()->toString(), -1, PREG_SPLIT_NO_EMPTY);

        return implode(' ', array_map(
            static fn (string $word): string => self::ABBREVIATIONS[$word] ?? $word,
            false === $words ? [] : $words,
        ));
    }

    /**
     * 0 for the same name, 1 for a name starting with the text, 2 for a following word starting with it.
     */
    private static function nameRank(string $name, string $text): ?int
    {
        return match (true) {
            $name === $text => 0,
            str_starts_with($name, $text) => 1,
            str_contains($name, ' '.$text) => 2,
            default => null,
        };
    }

    /**
     * 0 for a zip code starting with the text: zip codes all have 5 digits, so the same ones are found anyway.
     *
     * @param list<string> $zipcodes
     */
    private static function zipcodeRank(array $zipcodes, string $text): ?int
    {
        foreach ($zipcodes as $zipcode) {
            if (str_starts_with($zipcode, $text)) {
                return 0;
            }
        }

        return null;
    }

    /**
     * @param Row $commune
     */
    private static function toCommune(array $commune): Commune
    {
        [$code, $name, $zipcodes, $latitude, $longitude, $population] = $commune;

        return new Commune($code, $name, $zipcodes, $latitude, $longitude, $population);
    }

    /**
     * @return list<Row>
     */
    private function communes(): array
    {
        if (null !== $this->communes) {
            return $this->communes;
        }

        if (!is_file($this->path)) {
            $this->downloadOnce();
        }

        $content = @file_get_contents($this->path);
        if (false === $content) {
            throw new CommunesUnavailableException(sprintf('Could not read the communes file %s.', $this->path));
        }

        try {
            $rows = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw $this->corrupted($e);
        }

        $communes = [];
        foreach (is_array($rows) && array_is_list($rows) ? $rows : [] as $row) {
            if (!self::isRow($row)) {
                throw $this->corrupted();
            }
            $communes[] = $row;
        }
        if ([] === $communes) {
            throw $this->corrupted();
        }

        return $this->communes = $communes;
    }

    private function corrupted(?JsonException $previous = null): CommunesUnavailableException
    {
        return new CommunesUnavailableException(sprintf('The communes file %s is corrupted: delete it to download it again.', $this->path), previous: $previous);
    }

    /**
     * The autocomplete sends a request per keystroke: only the first one downloads, the others wait for its file.
     */
    private function downloadOnce(): void
    {
        $lock = $this->lockFactory->createLock('admin-communes-download', self::DOWNLOAD_LOCK_TTL);
        try {
            $lock->acquire(true);
        } catch (LockExceptionInterface $e) {
            throw new CommunesUnavailableException(sprintf('Could not wait for the download of the communes: %s', $e->getMessage()), previous: $e);
        }

        try {
            if (!is_file($this->path)) {
                $this->download();
            }
        } finally {
            $lock->release();
        }
    }

    private function download(): void
    {
        try {
            $response = $this->httpClient->request('GET', self::DOWNLOAD_URL, ['timeout' => self::DOWNLOAD_TIMEOUT]);
            $communes = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        } catch (ExceptionInterface|JsonException $e) {
            throw new CommunesUnavailableException(sprintf('Could not download the communes: %s', $e->getMessage()), previous: $e);
        }

        $rows = [];
        foreach (is_array($communes) ? $communes : [] as $commune) {
            $row = is_array($commune) ? self::toRow($commune) : null;
            if (null !== $row) {
                $rows[] = $row;
            }
        }
        if ([] === $rows) {
            throw new CommunesUnavailableException('The downloaded list of the communes is empty.');
        }

        try {
            // dumpFile() writes a temporary file, then renames it: a failed download never leaves a partial file. The
            // floats keep their fraction, so that the file is read back as written.
            $this->filesystem->dumpFile($this->path, json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
        } catch (IOException|JsonException $e) {
            throw new CommunesUnavailableException(sprintf('Could not write the communes file %s: %s', $this->path, $e->getMessage()), previous: $e);
        }
    }

    /**
     * @param array<mixed> $commune a commune of geo.api.gouv.fr
     *
     * @return Row|null null without code, name or centre
     */
    private static function toRow(array $commune): ?array
    {
        $code = $commune['code'] ?? null;
        $name = $commune['nom'] ?? null;
        $centre = $commune['centre'] ?? null;
        $coordinates = is_array($centre) ? $centre['coordinates'] ?? null : null;
        // GeoJSON points are [longitude, latitude]
        $longitude = is_array($coordinates) ? $coordinates[0] ?? null : null;
        $latitude = is_array($coordinates) ? $coordinates[1] ?? null : null;
        if (!is_string($code) || !is_string($name) || !self::isNumber($latitude) || !self::isNumber($longitude)) {
            return null;
        }

        $zipcodes = $commune['codesPostaux'] ?? [];
        $population = $commune['population'] ?? 0;

        return [
            $code,
            $name,
            is_array($zipcodes) ? array_values(array_filter($zipcodes, is_string(...))) : [],
            (float) $latitude,
            (float) $longitude,
            is_int($population) ? $population : 0,
            self::normalize($name),
        ];
    }

    /**
     * Whether a row of the file has the layout written by download().
     *
     * @phpstan-assert-if-true Row $row
     */
    private static function isRow(mixed $row): bool
    {
        if (!is_array($row) || 7 !== count($row) || !array_is_list($row)) {
            return false;
        }

        [$code, $name, $zipcodes, $latitude, $longitude, $population, $key] = $row;

        return is_string($code) && is_string($name) && is_float($latitude) && is_float($longitude) && is_int($population) && is_string($key)
            && is_array($zipcodes) && array_is_list($zipcodes) && array_all($zipcodes, static fn (mixed $zipcode): bool => is_string($zipcode));
    }

    /**
     * @phpstan-assert-if-true float|int $value
     */
    private static function isNumber(mixed $value): bool
    {
        return is_float($value) || is_int($value);
    }
}
