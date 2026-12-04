<?php

declare(strict_types=1);

namespace App\Admin\Infrastructure\Http;

use App\Admin\Domain\Exception\AddressesUnavailableException;
use App\Admin\Domain\Model\Address;
use App\Admin\Domain\Service\AddressSearchInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The geocoding of the Géoplateforme of IGN: the addresses of the BAN and the named places, in France only.
 */
final readonly class IgnAddressSearch implements AddressSearchInterface
{
    public const string URL = 'https://data.geopf.fr/geocodage/search';

    /** The service rejects a text out of these bounds, or which doesn't start with a letter or a digit */
    private const int MIN_LENGTH = 3;

    private const int MAX_LENGTH = 200;

    /** The municipal arrondissements of Paris, Lyon and Marseille */
    private const string ARRONDISSEMENT = '/ \d+(er|e) Arrondissement$/';

    public function __construct(
        private HttpClientInterface $httpClient,
    ) {
    }

    public function search(string $text, int $limit): array
    {
        $text = mb_substr((string) preg_replace('/^[^\p{L}\p{N}]+/u', '', trim($text)), 0, self::MAX_LENGTH);
        if (mb_strlen($text) < self::MIN_LENGTH) {
            return [];
        }

        try {
            $features = $this->httpClient->request('GET', self::URL, [
                'query' => ['q' => $text, 'index' => 'address,poi', 'limit' => $limit, 'autocomplete' => 1],
                'timeout' => 5,
            ])->toArray()['features'] ?? [];
        } catch (ExceptionInterface $e) {
            throw new AddressesUnavailableException(sprintf('Could not search the addresses: %s', $e->getMessage()), previous: $e);
        }

        $addresses = [];
        foreach (is_array($features) ? $features : [] as $feature) {
            $address = is_array($feature) ? self::fromFeature($feature) : null;
            if ($address instanceof Address) {
                $addresses[] = $address;
            }
        }

        return $addresses;
    }

    /**
     * @param array<mixed> $feature a GeoJSON feature of the Géoplateforme
     */
    private static function fromFeature(array $feature): ?Address
    {
        $geometry = $feature['geometry'] ?? null;
        $properties = $feature['properties'] ?? null;
        // GeoJSON points are [longitude, latitude]
        [$longitude, $latitude] = is_array($geometry) && is_array($geometry['coordinates'] ?? null) ? $geometry['coordinates'] + [null, null] : [null, null];
        if (!is_array($properties) || !is_numeric($latitude) || !is_numeric($longitude)) {
            return null;
        }

        if ('poi' === ($properties['_type'] ?? null)) {
            $name = self::string($properties['toponym'] ?? null);
            $postcodes = is_array($properties['postcode'] ?? null) ? $properties['postcode'] : [];
            $cities = is_array($properties['city'] ?? null) ? $properties['city'] : [];
            // The commune rather than its municipal arrondissement
            $city = self::string(array_find($cities, static fn (mixed $city): bool => is_string($city) && 1 !== preg_match(self::ARRONDISSEMENT, $city)));
            // Several zip codes are the commune's, not the place's
            $zipcode = 1 === count($postcodes) ? self::string($postcodes[0] ?? null) : null;

            // A commune has no city; the area named after it neither locates a church
            if (null === $name || null === $city || $name === $city) {
                return null;
            }

            return new Address($name.', '.trim("{$zipcode} {$city}"), (float) $latitude, (float) $longitude, null, $zipcode, $city);
        }

        $label = self::string($properties['label'] ?? null);

        // Same for a commune found by its name
        return null === $label || 'municipality' === ($properties['type'] ?? null) ? null : new Address(
            $label,
            (float) $latitude,
            (float) $longitude,
            self::string($properties['name'] ?? null),
            self::string($properties['postcode'] ?? null),
            self::string($properties['city'] ?? null),
        );
    }

    private static function string(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
