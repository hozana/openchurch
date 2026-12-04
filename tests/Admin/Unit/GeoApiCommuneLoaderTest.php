<?php

declare(strict_types=1);

namespace App\Tests\Admin\Unit;

use App\Admin\Domain\Exception\CommunesUnavailableException;
use App\Admin\Domain\Model\Commune;
use App\Admin\Infrastructure\Http\GeoApiCommuneLoader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class GeoApiCommuneLoaderTest extends TestCase
{
    /** Communes as geo.api.gouv.fr returns them */
    private const array COMMUNES = [
        ['code' => '69123', 'nom' => 'Lyon', 'codesPostaux' => ['69001', '69002'], 'centre' => ['type' => 'Point', 'coordinates' => [4.8351, 45.758]], 'population' => 519127],
        ['code' => '27377', 'nom' => 'Lyons-la-Forêt', 'codesPostaux' => ['27480'], 'centre' => ['type' => 'Point', 'coordinates' => [1.4761, 49.3969]], 'population' => 756],
        ['code' => '42218', 'nom' => 'Saint-Étienne', 'codesPostaux' => ['42000', '42100'], 'centre' => ['type' => 'Point', 'coordinates' => [4.379, 45.4301]], 'population' => 174082],
        // Without centre, or without code: ignored
        ['code' => '55050', 'nom' => 'Lyon-sans-centre', 'codesPostaux' => ['55000']],
        ['nom' => 'Sans code', 'centre' => ['type' => 'Point', 'coordinates' => [1.0, 45.0]]],
    ];

    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().'/communes-test-'.bin2hex(random_bytes(6)).'.php';
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->path);
    }

    public function testTheCommunesAreDownloadedOnce(): void
    {
        $client = new MockHttpClient([new MockResponse(json_encode(self::COMMUNES, JSON_THROW_ON_ERROR))]);

        $lyon = $this->loader($client)->ofCode('69123');
        self::assertEquals(new Commune('69123', 'Lyon', ['69001', '69002'], 45.758, 4.8351), $lyon);
        self::assertNull($this->loader($client)->ofCode('55050'));
        self::assertSame(1, $client->getRequestsCount());
    }

    public function testSearch(): void
    {
        $loader = $this->loader(new MockHttpClient([new MockResponse(json_encode(self::COMMUNES, JSON_THROW_ON_ERROR))]));

        self::assertSame(['69123', '27377'], self::codes($loader->search('lyon', 10)), 'The most populated first');
        self::assertSame(['69123'], self::codes($loader->search('lyon', 1)));
        self::assertSame(['42218'], self::codes($loader->search('SAINT-etienne', 10)), 'Whatever the case, the accents and the punctuation');
        self::assertSame(['42218'], self::codes($loader->search('421', 10)));
        self::assertSame([], $loader->search(' - ', 10));
    }

    public function testAFailedDownloadLeavesNoFile(): void
    {
        $loader = $this->loader(new MockHttpClient([new MockResponse('', ['http_code' => 503])]));

        try {
            $loader->ofCode('69123');
            self::fail('The download failed');
        } catch (CommunesUnavailableException) {
            self::assertFileDoesNotExist($this->path);
        }
    }

    private function loader(MockHttpClient $client): GeoApiCommuneLoader
    {
        return new GeoApiCommuneLoader($client, new Filesystem(), $this->path);
    }

    /**
     * @param list<Commune> $communes
     *
     * @return list<string>
     */
    private static function codes(array $communes): array
    {
        return array_map(static fn (Commune $commune): string => $commune->code, $communes);
    }
}
