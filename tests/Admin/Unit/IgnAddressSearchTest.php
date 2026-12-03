<?php

declare(strict_types=1);

namespace App\Tests\Admin\Unit;

use App\Admin\Domain\Exception\AddressesUnavailableException;
use App\Admin\Domain\Model\Address;
use App\Admin\Infrastructure\Http\IgnAddressSearch;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

final class IgnAddressSearchTest extends TestCase
{
    /** Features as the Géoplateforme returns them */
    private const array FEATURES = [
        ['geometry' => ['coordinates' => [4.835769, 45.76511]], 'properties' => [
            '_type' => 'address', 'type' => 'housenumber', 'label' => '12 Rue de la République 69002 Lyon',
            'name' => '12 Rue de la République', 'postcode' => '69002', 'city' => 'Lyon',
        ]],
        ['geometry' => ['coordinates' => [4.836016, 45.76637]], 'properties' => [
            '_type' => 'address', 'type' => 'street', 'label' => 'Rue de la République 69001 Lyon',
            'name' => 'Rue de la République', 'postcode' => '69001', 'city' => 'Lyon',
        ]],
        ['geometry' => ['coordinates' => [4.825283, 45.757699]], 'properties' => [
            '_type' => 'poi', 'name' => ['Église Saint-Georges'], 'toponym' => 'Église Saint-Georges',
            'postcode' => ['69005'], 'city' => ['Lyon 5e Arrondissement', 'Lyon'], 'citycode' => ['69385', '69123'],
        ]],
        ['geometry' => ['coordinates' => [2.334872, 48.851051]], 'properties' => [
            '_type' => 'poi', 'name' => ['Église Saint-Sulpice'], 'toponym' => 'Église Saint-Sulpice',
            'postcode' => ['75006'], 'city' => ['Paris', 'Paris 6e Arrondissement'], 'citycode' => ['75056', '75106'],
        ]],
        ['geometry' => ['coordinates' => [7.27, 43.71]], 'properties' => [
            '_type' => 'poi', 'name' => ["Église Sainte-Jeanne d'Arc"], 'toponym' => "Église Sainte-Jeanne d'Arc",
            'category' => ['culte chrétien'], 'postcode' => ['06000', '06100', '06200', '06300'], 'city' => ['Nice'], 'citycode' => ['06088'],
        ]],
        // Ignored: without position, a commune, as an address or a named place, the area or the arrondissement named
        // after it, a named place without name
        ['properties' => ['_type' => 'address', 'label' => 'Sans position']],
        ['geometry' => ['coordinates' => [4.835, 45.758]], 'properties' => [
            '_type' => 'address', 'type' => 'municipality', 'label' => 'Lyon', 'name' => 'Lyon', 'postcode' => '69001', 'city' => 'Lyon',
        ]],
        ['geometry' => ['coordinates' => [4.824436, 45.767476]], 'properties' => [
            '_type' => 'poi', 'toponym' => 'Lyon', 'category' => ['administratif', 'commune'], 'postcode' => ['69001'], 'citycode' => ['69123'],
        ]],
        ['geometry' => ['coordinates' => [4.829464, 45.763107]], 'properties' => [
            '_type' => 'poi', 'toponym' => 'Lyon', 'category' => ['lieu-dit habité', "zone d'habitation"], 'city' => ['Lyon'], 'citycode' => ['69123'],
        ]],
        ['geometry' => ['coordinates' => [4.81, 45.76]], 'properties' => [
            '_type' => 'poi', 'toponym' => 'Lyon 5e Arrondissement', 'category' => ['administratif', 'arrondissement municipal'],
            'city' => ['Lyon 5e Arrondissement'], 'citycode' => ['69385', '69123'],
        ]],
        ['geometry' => ['coordinates' => [4.83, 45.76]], 'properties' => ['_type' => 'poi', 'postcode' => ['69005'], 'city' => ['Lyon']]],
    ];

    public function testSearch(): void
    {
        $response = new JsonMockResponse(['features' => self::FEATURES]);

        self::assertEquals([
            new Address('12 Rue de la République 69002 Lyon', 45.76511, 4.835769, '12 Rue de la République', '69002', 'Lyon'),
            new Address('Rue de la République 69001 Lyon', 45.76637, 4.836016, 'Rue de la République', '69001', 'Lyon'),
            // A named place has no street, and its city is the commune, whatever the order of the arrondissement
            new Address('Église Saint-Georges, 69005 Lyon', 45.757699, 4.825283, null, '69005', 'Lyon'),
            new Address('Église Saint-Sulpice, 75006 Paris', 48.851051, 2.334872, null, '75006', 'Paris'),
            // Several zip codes are those of the commune
            new Address("Église Sainte-Jeanne d'Arc, Nice", 43.71, 7.27, null, null, 'Nice'),
        ], new IgnAddressSearch(new MockHttpClient($response))->search(' « église saint-georges ', 5));
        // The service rejects a text which doesn't start with a letter or a digit
        self::assertSame(IgnAddressSearch::URL.'?q=%C3%A9glise%20saint-georges&index=address%2Cpoi&limit=5&autocomplete=1', $response->getRequestUrl());
    }

    public function testTheTextIsKeptWithinTheBoundsOfTheService(): void
    {
        $client = new MockHttpClient([]);
        self::assertSame([], new IgnAddressSearch($client)->search(' ly ', 5));
        self::assertSame([], new IgnAddressSearch($client)->search('« - »', 5));
        self::assertSame(0, $client->getRequestsCount());

        $response = new JsonMockResponse(['features' => []]);
        new IgnAddressSearch(new MockHttpClient($response))->search(str_repeat('é', 250), 5);
        self::assertStringContainsString('q='.str_repeat('%C3%A9', 200).'&', $response->getRequestUrl());
    }

    public function testAFailureIsReported(): void
    {
        $this->expectException(AddressesUnavailableException::class);

        new IgnAddressSearch(new MockHttpClient(new MockResponse('', ['http_code' => 503])))->search('lyon', 5);
    }
}
