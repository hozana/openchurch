<?php

declare(strict_types=1);

namespace App\Tests\Admin\Acceptance;

use App\Admin\Domain\Model\AdminUser;
use App\Agent\Domain\Model\Agent;
use App\Field\Domain\Enum\FieldCommunity;
use App\Field\Domain\Enum\FieldEngine;
use App\Field\Domain\Enum\FieldPlace;
use App\Field\Domain\Enum\FieldReliability;
use App\Field\Domain\Model\Field;
use App\FieldHolder\Community\Domain\Enum\CommunityType;
use App\FieldHolder\Community\Domain\Model\Community;
use App\FieldHolder\Community\Domain\Service\SearchHelperInterface;
use App\FieldHolder\Place\Application\PlaceSearchIndexer;
use App\FieldHolder\Place\Domain\Enum\PlaceDeletionReason;
use App\FieldHolder\Place\Domain\Enum\PlaceState;
use App\FieldHolder\Place\Domain\Model\Place;
use App\Shared\Domain\Enum\SearchIndex;
use App\Tests\Admin\DummyFactory\DummyAdminUserFactory;
use App\Tests\Agent\DummyFactory\DummyAgentFactory;
use App\Tests\Field\DummyFactory\DummyFieldFactory;
use App\Tests\FieldHolder\Community\DummyFactory\DummyCommunityFactory;
use App\Tests\FieldHolder\Place\DummyFactory\DummyPlaceFactory;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

/**
 * The soft deletion of places, and its withdrawal. The communes come from tests/Admin/Fixtures/communes.json: Lyon
 * (69123) is centered on 45.758, 4.8351.
 */
final class AdminPlaceDeletionTest extends WebTestCase
{
    use Factories;

    private const string LYON = '69123';

    private KernelBrowser $client;

    private SearchHelperInterface $searchHelper;

    private Agent $scraper;

    private AdminUser $adminUser;

    private Community $parish;

    private Place $place;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->searchHelper = self::getContainer()->get(SearchHelperInterface::class);
        $this->searchHelper->deleteIndex(SearchIndex::PLACE);
        $this->searchHelper->ensureIndex(SearchIndex::PLACE);

        $this->scraper = DummyAgentFactory::createOne(['name' => 'scraper']);
        $this->adminUser = DummyAdminUserFactory::createOne(['email' => 'admin@openchurch.test']);
        $this->parish = DummyCommunityFactory::createOne(['fields' => [
            $this->scraperField(FieldCommunity::TYPE, CommunityType::PARISH->value),
            $this->scraperField(FieldCommunity::NAME, 'Paroisse Saint-Jean'),
        ]]);
        $this->place = $this->place('Église Saint-Georges', [
            FieldPlace::LATITUDE->value => 45.757,
            FieldPlace::LONGITUDE->value => 4.827,
            FieldPlace::PARENT_COMMUNITIES->value => new ArrayCollection([$this->parish]),
        ]);
        // Indexed as a write does
        self::getContainer()->get(PlaceSearchIndexer::class)->index($this->place);
        $this->searchHelper->refresh(SearchIndex::PLACE);
    }

    public function testTheActionsRequireAnAdmin(): void
    {
        $this->client->request('POST', "/admin/places/{$this->place->id}/delete", ['place_deletion' => ['reason' => 'garbage']]);
        self::assertResponseRedirects('http://localhost/admin/login');
        $this->client->request('POST', "/admin/places/{$this->place->id}/restore", server: ['HTTP_AUTHORIZATION' => "Bearer {$this->scraper->apiKey}"]);
        self::assertResponseRedirects('http://localhost/admin/login');

        self::assertFalse($this->reloadedPlace()->isDeleted());
    }

    public function testDeleteAndRestore(): void
    {
        $this->client->loginUser($this->adminUser, 'admin');
        $editUrl = "/admin/places/{$this->place->id}/edit?commune=69123";
        $crawler = $this->client->request('GET', $editUrl);
        self::assertSelectorNotExists('.alert.deleted');
        self::assertSame(
            ['', 'garbage', 'duplicate', 'destroyed', 'desecrated'],
            $crawler->filter('#place_deletion_reason option')->each(static fn ($option): string => (string) $option->attr('value')),
        );
        self::assertSelectorTextContains('#place_deletion_reason', 'Désacralisé');

        $this->client->submit($crawler->filter('#place-deletion-form')->form([
            'place_deletion[reason]' => PlaceDeletionReason::DESTROYED->value,
            'place_deletion[explanation]' => 'Incendie de 2024',
        ]));
        self::assertResponseRedirects($editUrl, message: 'The search is kept');

        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-success', 'Le lieu a été supprimé.');
        self::assertSelectorTextContains('.alert.deleted .deletion-reason', 'Détruit');
        self::assertSelectorTextContains('.alert.deleted', 'Incendie de 2024');
        self::assertSelectorNotExists('#place-deletion-form');
        self::assertTrue($this->reloadedPlace()->isDeleted());
        self::assertNotContains((string) $this->place->id, $this->searchedPlaceIds(), 'Out of the search of nearby parishes');
        self::assertNotContains((string) $this->place->id, $this->apiPlaceIds());

        $this->client->submit($crawler->filter('form.restore')->form());
        self::assertResponseRedirects($editUrl);

        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-success', 'Le lieu a été restauré.');
        self::assertSelectorNotExists('.alert.deleted');
        self::assertSelectorExists('#place-deletion-form');
        self::assertFalse($this->reloadedPlace()->isDeleted());
        self::assertContains((string) $this->place->id, $this->searchedPlaceIds());
        self::assertContains((string) $this->place->id, $this->apiPlaceIds());
    }

    public function testTheReasonIsMandatory(): void
    {
        $this->client->loginUser($this->adminUser, 'admin');
        $crawler = $this->client->request('GET', "/admin/places/{$this->place->id}/edit");

        $this->client->submit($crawler->filter('#place-deletion-form')->form(['place_deletion[explanation]' => 'Incendie de 2024']));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#place-deletion-form', 'Un motif de suppression est obligatoire.');
        self::assertInputValueSame('place_deletion[explanation]', 'Incendie de 2024', 'The input of the admin is kept');
        self::assertSelectorExists('#place-fields-form', 'The rest of the page is displayed');
        self::assertFalse($this->reloadedPlace()->isDeleted());
    }

    public function testDeletionFormCsrfProtection(): void
    {
        $this->client->loginUser($this->adminUser, 'admin');
        $this->client->request('POST', "/admin/places/{$this->place->id}/delete", [
            'place_deletion' => ['reason' => 'garbage', '_token' => 'csrf-token'],
        ], server: ['HTTP_ORIGIN' => 'https://attacker.example']);

        self::assertResponseStatusCodeSame(422);
        self::assertFalse($this->reloadedPlace()->isDeleted());
    }

    public function testRestoreRequiresAValidCsrfToken(): void
    {
        $deleted = $this->place('Chapelle détruite', [], adminDeletion: true);
        $this->client->loginUser($this->adminUser, 'admin');

        $this->client->request('POST', "/admin/places/{$deleted->id}/restore", ['_token' => 'wrong']);

        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->reloadedPlace($deleted)->isDeleted());
    }

    public function testAPlaceDeletedByAnotherAgentCannotBeRestoredFromTheAdmin(): void
    {
        $deleted = $this->place('Chapelle détruite', [
            FieldPlace::STATE->value => PlaceState::DELETED->value,
            FieldPlace::DELETION_REASON->value => PlaceDeletionReason::DESTROYED->value,
        ]);
        $this->client->loginUser($this->adminUser, 'admin');
        $this->client->request('GET', "/admin/places/{$deleted->id}/edit");

        self::assertSelectorTextContains('.alert.deleted .deletion-reason', 'Détruit');
        self::assertSelectorTextContains('.alert.deleted', "l'admin ne peut pas le restaurer");
        self::assertSelectorNotExists('form.restore');
        self::assertSelectorNotExists('#place-deletion-form');
    }

    /**
     * Another agent deletes the place as well: withdrawing the deletion of the admins doesn't bring it back.
     */
    public function testRestoringAPlaceAnotherAgentDeletesAsWell(): void
    {
        $deleted = $this->place('Chapelle détruite', [
            FieldPlace::STATE->value => PlaceState::DELETED->value,
            FieldPlace::DELETION_REASON->value => PlaceDeletionReason::DESTROYED->value,
        ], adminDeletion: true);
        $this->client->loginUser($this->adminUser, 'admin');
        $crawler = $this->client->request('GET', "/admin/places/{$deleted->id}/edit");

        $this->client->submit($crawler->filter('form.restore')->form());
        $this->client->followRedirect();

        self::assertSelectorTextContains('.alert-warning', 'un autre agent donne toujours ce lieu comme supprimé');
        self::assertTrue($this->reloadedPlace($deleted)->isDeleted());
        self::assertSelectorTextContains('.alert.deleted', "l'admin ne peut pas le restaurer");
    }

    /**
     * Deleting a place already deleted, from a page displayed before, is rejected on the page.
     */
    public function testARejectedDeletionDisplaysItsError(): void
    {
        $deleted = $this->place('Chapelle détruite', [
            FieldPlace::STATE->value => PlaceState::DELETED->value,
            FieldPlace::DELETION_REASON->value => PlaceDeletionReason::DESTROYED->value,
        ]);
        $this->client->loginUser($this->adminUser, 'admin');
        // The token of the deletion form is the same for every place
        $token = $this->client->request('GET', "/admin/places/{$this->place->id}/edit")->filter('#place_deletion__token')->attr('value');

        $this->client->request('POST', "/admin/places/{$deleted->id}/delete", ['place_deletion' => ['reason' => 'duplicate', '_token' => $token]]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#place-deletion-form', 'Ce lieu est déjà supprimé.');
        self::assertNull($this->reloadedPlace($deleted)->getFieldByNameAndAgent(FieldPlace::STATE, $this->adminUser->agent));
    }

    public function testRestoringASecondParishChurchIsRejected(): void
    {
        $deleted = $this->place('Cathédrale Saint-Jean', [
            FieldPlace::IS_PARISH_CHURCH->value => true,
            FieldPlace::PARENT_COMMUNITIES->value => new ArrayCollection([$this->parish]),
        ], adminDeletion: true);
        $this->place('Église Saint-Paul', [
            FieldPlace::IS_PARISH_CHURCH->value => true,
            FieldPlace::PARENT_COMMUNITIES->value => new ArrayCollection([$this->parish]),
        ]);
        $this->client->loginUser($this->adminUser, 'admin');
        $crawler = $this->client->request('GET', "/admin/places/{$deleted->id}/edit");

        $this->client->submit($crawler->filter('form.restore')->form());
        $this->client->followRedirect();

        self::assertSelectorTextContains('.alert-danger', "« Église Saint-Paul » est déjà l'église paroissiale de « Paroisse Saint-Jean ».");
        self::assertSelectorTextContains('.alert-danger', 'Ou décochez « Église paroissiale » sur ce lieu avant de le restaurer.');
        self::assertTrue($this->reloadedPlace($deleted)->isDeleted());
    }

    public function testUnknownPlace(): void
    {
        $this->client->loginUser($this->adminUser, 'admin');
        $this->client->request('POST', '/admin/places/'.Uuid::v7().'/delete');

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @param array<string, mixed> $values
     * @param bool                 $adminDeletion whether the admin agent deletes the place
     */
    private function place(string $name, array $values, bool $adminDeletion = false): Place
    {
        $fields = [$this->scraperField(FieldPlace::NAME, $name)];
        foreach ($values as $fieldName => $value) {
            $fields[] = $this->scraperField(FieldPlace::from($fieldName), $value);
        }
        if ($adminDeletion) {
            foreach ([FieldPlace::STATE->value => PlaceState::DELETED->value, FieldPlace::DELETION_REASON->value => PlaceDeletionReason::GARBAGE->value] as $fieldName => $value) {
                $fields[] = DummyFieldFactory::createOne([
                    'name' => $fieldName,
                    'stringVal' => $value,
                    'agent' => $this->adminUser->agent,
                    'engine' => FieldEngine::HUMAN,
                    'reliability' => FieldReliability::HIGH,
                ]);
            }
        }

        return DummyPlaceFactory::createOne(['fields' => $fields]);
    }

    private function scraperField(FieldCommunity|FieldPlace $name, mixed $value): Field
    {
        return DummyFieldFactory::createOne([
            'name' => $name->value,
            Field::getPropertyName($name) => $value,
            'agent' => $this->scraper,
            'engine' => FieldEngine::SCRAPER,
            'reliability' => FieldReliability::HIGH,
        ]);
    }

    private function reloadedPlace(?Place $place = null): Place
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $reloaded = $em->find(Place::class, ($place ?? $this->place)->id);
        self::assertInstanceOf(Place::class, $reloaded);

        return $reloaded;
    }

    /**
     * @return list<string> the ids of the places the admin search finds around Lyon
     */
    private function searchedPlaceIds(): array
    {
        $this->searchHelper->refresh(SearchIndex::PLACE);
        $crawler = $this->client->request('GET', '/admin/places', ['commune' => self::LYON]);

        return $crawler->filter('tr.place')->each(static fn ($row): string => (string) $row->attr('data-place-id'));
    }

    /**
     * @return list<string> the ids of the places the API lists
     */
    private function apiPlaceIds(): array
    {
        $apiHost = self::getContainer()->getParameter('host_api');
        self::assertIsString($apiHost);
        $this->client->request('GET', "{$apiHost}/places", server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $places = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($places);

        return array_values(array_map(static fn (array $place): string => $place['id'], $places));
    }
}
