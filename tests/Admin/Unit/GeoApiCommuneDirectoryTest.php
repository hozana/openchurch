<?php

declare(strict_types=1);

namespace App\Tests\Admin\Unit;

use App\Admin\Domain\Exception\CommunesUnavailableException;
use App\Admin\Domain\Model\Commune;
use App\Admin\Infrastructure\File\GeoApiCommuneDirectory;
use Closure;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\BlockingStoreInterface;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

final class GeoApiCommuneDirectoryTest extends TestCase
{
    /** Communes as geo.api.gouv.fr returns them */
    private const array GEO_API_COMMUNES = [
        ['code' => '69123', 'nom' => 'Lyon', 'codesPostaux' => ['69001', '69002', '69003', '69004', '69005', '69006', '69007', '69008', '69009'], 'centre' => ['type' => 'Point', 'coordinates' => [4.8351, 45.758]], 'population' => 519127],
        ['code' => '69381', 'nom' => 'Lyon 1er Arrondissement', 'codesPostaux' => ['69001'], 'centre' => ['type' => 'Point', 'coordinates' => [4.8298, 45.7699]], 'population' => 29000],
        ['code' => '03080', 'nom' => 'Cognat-Lyonne', 'codesPostaux' => ['03110'], 'centre' => ['type' => 'Point', 'coordinates' => [3.3002, 46.11]], 'population' => 706],
        ['code' => '27377', 'nom' => 'Lyons-la-Forêt', 'codesPostaux' => ['27480'], 'centre' => ['type' => 'Point', 'coordinates' => [1.4761, 49.3969]], 'population' => 756],
        ['code' => '42059', 'nom' => 'Chazelles-sur-Lyon', 'codesPostaux' => ['42140'], 'centre' => ['type' => 'Point', 'coordinates' => [4.3717, 45.6293]], 'population' => 5543],
        ['code' => '42218', 'nom' => 'Saint-Étienne', 'codesPostaux' => ['42000', '42100'], 'centre' => ['type' => 'Point', 'coordinates' => [4.379, 45.4301]], 'population' => 174082],
        ['code' => '76575', 'nom' => 'Saint-Étienne-du-Rouvray', 'codesPostaux' => ['76800'], 'centre' => ['type' => 'Point', 'coordinates' => [1.0947, 49.3787]], 'population' => 28000],
        ['code' => '69029', 'nom' => 'Bron', 'codesPostaux' => ['69500'], 'centre' => ['type' => 'Point', 'coordinates' => [4.9093, 45.7386]]],
        // Homonyms of the same population: by name, whatever their order here
        ['code' => '01002', 'nom' => 'Saint-Sulpice-le-Vieux', 'codesPostaux' => ['01001'], 'centre' => ['type' => 'Point', 'coordinates' => [5, 46]], 'population' => 100],
        ['code' => '01001', 'nom' => 'Saint-Sulpice', 'codesPostaux' => ['01001'], 'centre' => ['type' => 'Point', 'coordinates' => [5.1, 46.1]], 'population' => 100],
        // Without centre: it can't be searched around
        ['code' => '55050', 'nom' => 'Lyon-sans-centre', 'codesPostaux' => ['55000'], 'population' => 0],
        // Malformed ones
        ['nom' => 'Sans code', 'centre' => ['type' => 'Point', 'coordinates' => [1.0, 45.0]]],
        'not a commune',
    ];

    private string $directory;

    private string $path;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/communes-test-'.bin2hex(random_bytes(6));
        $this->path = $this->directory.'/cache/communes.json';
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testTheCommunesAreDownloadedOnceIntoTheFile(): void
    {
        $requests = 0;
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requests): MockResponse {
            ++$requests;
            self::assertSame('GET', $method);
            self::assertSame(GeoApiCommuneDirectory::DOWNLOAD_URL, $url);

            return new MockResponse(json_encode(self::GEO_API_COMMUNES, JSON_THROW_ON_ERROR));
        });

        $lyon = $this->directory($client)->ofCode('69123');

        self::assertEquals(new Commune('69123', 'Lyon', ['69001', '69002', '69003', '69004', '69005', '69006', '69007', '69008', '69009'], 45.758, 4.8351, 519127), $lyon);
        self::assertFileExists($this->path);
        self::assertSame([$this->path], glob($this->directory.'/cache/*'), 'No temporary file is left');

        // Another request reads the file
        $bron = $this->directory($client)->ofCode('69029');
        self::assertSame(1, $requests);
        self::assertEquals(new Commune('69029', 'Bron', ['69500'], 45.7386, 4.9093, 0), $bron, 'Without population, it counts as 0');
        self::assertNull($this->directory($client)->ofCode('55050'), 'A commune without centre is left out');
        self::assertNull($this->directory($client)->ofCode('00000'));
        self::assertEquals(new Commune('01002', 'Saint-Sulpice-le-Vieux', ['01001'], 46.0, 5.0, 100), $this->directory($client)->ofCode('01002'), 'Integer coordinates are read back as floats');
    }

    /**
     * The autocomplete sends a request per keystroke: the requests waiting for the download of another one read its
     * file.
     */
    public function testTheCommunesDownloadedWhileWaitingForTheLockAreNotDownloadedAgain(): void
    {
        $path = $this->path;
        // The other request writes the file while this one waits for the lock
        $store = new class(static fn () => new Filesystem()->copy(__DIR__.'/../Fixtures/communes.json', $path)) implements BlockingStoreInterface {
            private bool $locked = false;

            public function __construct(private readonly Closure $onWait)
            {
            }

            public function waitAndSave(Key $key): void
            {
                ($this->onWait)();
                $this->locked = true;
            }

            public function save(Key $key): void
            {
                $this->locked = true;
            }

            public function delete(Key $key): void
            {
                $this->locked = false;
            }

            public function exists(Key $key): bool
            {
                return $this->locked;
            }

            public function putOffExpiration(Key $key, float $ttl): void
            {
            }
        };
        $client = new MockHttpClient(static fn (): never => self::fail('The communes are downloaded once'));

        $lyon = new GeoApiCommuneDirectory($client, new Filesystem(), new LockFactory($store), $this->path)->ofCode('69123');

        self::assertSame('Lyon', $lyon?->name);
    }

    public function testALockFailureIsReported(): void
    {
        $store = $this->createStub(BlockingStoreInterface::class);
        $store->method('waitAndSave')->willThrowException(new LockConflictedException('Locked by another process'));
        $client = new MockHttpClient(static fn (): never => self::fail('The communes are not downloaded without the lock'));

        $this->expectException(CommunesUnavailableException::class);
        $this->expectExceptionMessage('Could not wait for the download of the communes: Locked by another process');
        new GeoApiCommuneDirectory($client, new Filesystem(), new LockFactory($store), $this->path)->ofCode('69123');
    }

    public function testSearchByName(): void
    {
        $directory = $this->downloadedDirectory();

        self::assertSame(
            // The same name, then the names starting with the text, then those with a word starting with it: the most
            // populated first
            ['69123', '69381', '27377', '42059', '03080'],
            self::codes($directory->search('lyon', 20)),
        );
        self::assertSame(['69123', '69381'], self::codes($directory->search('lyon', 2)), 'The limit is kept');
        self::assertSame(['69381'], self::codes($directory->search('Lyon 1er', 20)));
    }

    public function testTheSearchIgnoresTheCaseTheAccentsAndThePunctuation(): void
    {
        $directory = $this->downloadedDirectory();

        self::assertSame(['42218', '76575'], self::codes($directory->search('SAINT-ÉTIENNE', 20)));
        self::assertSame(['42218', '76575'], self::codes($directory->search('saint etienne', 20)));
        self::assertSame(['27377'], self::codes($directory->search('lyons la foret', 20)));
        self::assertSame(['76575'], self::codes($directory->search('étienne du', 20)), 'A following word can start the text');
    }

    public function testTheAbbreviationsOfSaintAreSpelledOut(): void
    {
        $directory = $this->downloadedDirectory();

        self::assertSame(['42218', '76575'], self::codes($directory->search('St Etienne', 20)));
        self::assertSame(['42218', '76575'], self::codes($directory->search('st-étienne', 20)));
        self::assertSame('sainte foy les lyon', GeoApiCommuneDirectory::normalize('Ste-Foy-lès-Lyon'));
        self::assertSame('stella plage', GeoApiCommuneDirectory::normalize('Stella-Plage'), 'Only the whole words are abbreviations');
    }

    public function testHomonymsOfTheSamePopulationAreSortedByName(): void
    {
        self::assertSame(['01001', '01002'], self::codes($this->downloadedDirectory()->search('01001', 20)));
    }

    public function testSearchByZipcode(): void
    {
        $directory = $this->downloadedDirectory();

        // The communes having this zip code, the most populated first
        self::assertSame(['69123', '69381'], self::codes($directory->search('69001', 20)));
        // Or a zip code starting with it
        self::assertSame(['69123', '69381', '69029'], self::codes($directory->search('69', 20)));
        self::assertSame(['42218'], self::codes($directory->search('42 100', 20)));
    }

    public function testAnEmptySearchFindsNothing(): void
    {
        $directory = $this->downloadedDirectory();

        self::assertSame([], $directory->search('', 20));
        self::assertSame([], $directory->search(' - ', 20));
        self::assertSame([], $directory->search('lyon', 0));
        self::assertSame([], $directory->search('Grenoble', 20));
    }

    public function testAFailedDownloadLeavesNoFile(): void
    {
        $directory = $this->directory(new MockHttpClient(new MockResponse('Service unavailable', ['http_code' => 503])));

        try {
            $directory->ofCode('69123');
            self::fail('A failed download is reported');
        } catch (CommunesUnavailableException $e) {
            self::assertStringContainsString('Could not download the communes', $e->getMessage());
        }
        self::assertFileDoesNotExist($this->path);

        // The next request downloads them again
        self::assertSame('Lyon', $this->downloadedDirectory()->ofCode('69123')?->name);
    }

    /**
     * @dataProvider invalidDownloads
     */
    public function testAnInvalidDownloadLeavesNoFile(string $body, string $message): void
    {
        $directory = $this->directory(new MockHttpClient(new MockResponse($body)));

        $this->expectException(CommunesUnavailableException::class);
        $this->expectExceptionMessage($message);
        try {
            $directory->search('lyon', 20);
        } finally {
            self::assertFileDoesNotExist($this->path);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidDownloads(): iterable
    {
        yield 'not JSON' => ['<html>maintenance</html>', 'Could not download the communes'];
        yield 'not a list' => ['"communes"', 'The downloaded list of the communes is empty.'];
        yield 'no valid commune' => ['[{"nom": "Sans code"}]', 'The downloaded list of the communes is empty.'];
    }

    /**
     * A file in another layout, written by hand or by another version, is reported rather than misread.
     *
     * @dataProvider corruptedFiles
     */
    public function testACorruptedFileIsReported(string $content): void
    {
        new Filesystem()->dumpFile($this->path, $content);

        $this->expectException(CommunesUnavailableException::class);
        $this->expectExceptionMessage("The communes file {$this->path} is corrupted: delete it to download it again.");
        $this->directory(new MockHttpClient())->ofCode('69123');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function corruptedFiles(): iterable
    {
        yield 'truncated' => ['[["69123", "Lyon"'];
        yield 'empty list' => ['[]'];
        yield 'not a list' => ['{"lyon": ["69123", "Lyon", ["69001"], 45.758, 4.8351, 519127, "lyon"]}'];
        yield 'objects' => ['[{"code": "69123", "name": "Lyon", "zipcodes": [], "latitude": 45.758, "longitude": 4.8351, "population": 0, "key": "lyon"}]'];
        yield 'missing column' => ['[["69123", "Lyon", ["69001"], 45.758, 4.8351, 519127]]'];
        yield 'wrong type' => ['[["69123", "Lyon", ["69001"], "45.758", 4.8351, 519127, "lyon"]]'];
        yield 'wrong zip code' => ['[["69123", "Lyon", [69001], 45.758, 4.8351, 519127, "lyon"]]'];
        yield 'a wrong row among valid ones' => ['[["69123", "Lyon", ["69001"], 45.758, 4.8351, 519127, "lyon"], null]'];
    }

    public function testAFailedWriteIsReported(): void
    {
        // The directory of the file can't be created: a file has its name
        new Filesystem()->dumpFile($this->directory.'/cache', 'not a directory');

        try {
            $this->downloadedDirectory()->ofCode('69123');
            self::fail('A failed write is reported');
        } catch (CommunesUnavailableException $e) {
            self::assertStringStartsWith("Could not write the communes file {$this->path}", $e->getMessage());
        }
        self::assertSame([$this->directory.'/cache'], glob($this->directory.'/cache*'), 'No temporary file is left');
    }

    /**
     * The tests read tests/Admin/Fixtures/communes.json: its normalized names must stay those download() writes.
     */
    public function testTheFixtureOfTheTestsIsValid(): void
    {
        $rows = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/communes.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($rows);
        foreach ($rows as $row) {
            self::assertIsArray($row);
            self::assertIsString($row[1]);
            self::assertSame(GeoApiCommuneDirectory::normalize($row[1]), $row[6]);
        }

        new Filesystem()->copy(__DIR__.'/../Fixtures/communes.json', $this->path);
        self::assertSame('Lyon', $this->directory(new MockHttpClient())->ofCode('69123')?->name, 'Its layout is the one of the file');
    }

    private function directory(MockHttpClient $client): GeoApiCommuneDirectory
    {
        return new GeoApiCommuneDirectory($client, new Filesystem(), new LockFactory(new FlockStore($this->directory)), $this->path);
    }

    private function downloadedDirectory(): GeoApiCommuneDirectory
    {
        return $this->directory(new MockHttpClient(new MockResponse(json_encode(self::GEO_API_COMMUNES, JSON_THROW_ON_ERROR))));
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
