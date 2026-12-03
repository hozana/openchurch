<?php

declare(strict_types=1);

namespace App\Tests\Admin\Acceptance;

use App\Admin\Domain\Model\AdminUser;
use App\Agent\Domain\Model\Agent;
use App\Field\Domain\Enum\FieldPlace;
use App\FieldHolder\Community\Domain\Service\SearchHelperInterface;
use App\FieldHolder\Place\Domain\Enum\PlaceDeletionReason;
use App\FieldHolder\Place\Domain\Enum\PlaceState;
use App\FieldHolder\Place\Domain\Model\Place;
use App\Shared\Domain\Enum\SearchIndex;
use App\Tests\Admin\DummyFactory\DummyAdminUserFactory;
use App\Tests\Agent\DummyFactory\DummyAgentFactory;
use App\Tests\FieldHolder\Community\DummyFactory\DummyCommunityFactory;
use App\Tests\FieldHolder\Place\DummyFactory\DummyPlaceFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

/**
 * The soft deletion of places. The communes come from tests/Admin/Fixtures/communes.php: Lyon
 * (69123) is centered on 45.758, 4.8351.
 */
final class AdminPlaceDeletionTest extends WebTestCase
{
    use Factories;

    private KernelBrowser $client;

    private SearchHelperInterface $searchHelper;

    private Agent $scraper;

    private AdminUser $adminUser;

    private Place $place;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->searchHelper = self::getContainer()->get(SearchHelperInterface::class);
        $this->searchHelper->deleteIndex(SearchIndex::PLACE);
        $this->searchHelper->createIndex(SearchIndex::PLACE);
        $this->searchHelper->putMapping(SearchIndex::PLACE);

        $this->scraper = DummyAgentFactory::createOne(['name' => 'scraper']);
        $this->adminUser = DummyAdminUserFactory::createOne(['email' => 'admin@openchurch.test']);
        $parish = DummyCommunityFactory::parish('Paroisse Saint-Jean');
        $this->place = DummyPlaceFactory::scraped($this->scraper, 'Église Saint-Georges', [
            FieldPlace::LATITUDE->value => 45.757,
            FieldPlace::LONGITUDE->value => 4.827,
            FieldPlace::PARENT_COMMUNITIES->value => [$parish],
        ]);
    }

    public function testTheActionsRequireAnAdmin(): void
    {
        $this->client->request('POST', "/admin/places/{$this->place->id}/delete", ['place_deletion' => ['reason' => 'garbage']]);
        self::assertResponseRedirects('http://localhost/admin/login');

        self::assertFalse($this->reloadedPlace()->isDeleted());
    }

    public function testDelete(): void
    {
        self::assertTrue($this->isIndexed());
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

        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-success', "L'église a été supprimée.");
        self::assertSelectorTextContains('.alert.deleted .deletion-reason', 'Détruit');
        self::assertSelectorTextContains('.alert.deleted', 'Incendie de 2024');
        self::assertSelectorNotExists('#place-deletion-form');
        self::assertTrue($this->reloadedPlace()->isDeleted());
        self::assertFalse($this->isIndexed(), 'The place leaves the index');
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

    public function testADeletedPlaceHasNoDeletionForm(): void
    {
        $deleted = DummyPlaceFactory::scraped($this->scraper, 'Chapelle détruite', [
            FieldPlace::STATE->value => PlaceState::DELETED->value,
            FieldPlace::DELETION_REASON->value => PlaceDeletionReason::DESTROYED->value,
        ]);
        $this->client->loginUser($this->adminUser, 'admin');
        $this->client->request('GET', "/admin/places/{$deleted->id}/edit");

        self::assertSelectorTextContains('.alert.deleted .deletion-reason', 'Détruit');
        self::assertSelectorNotExists('#place-deletion-form');
    }

    /**
     * Deleting a place already deleted, from a page displayed before, is rejected on the page.
     */
    public function testARejectedDeletionDisplaysItsError(): void
    {
        $deleted = DummyPlaceFactory::scraped($this->scraper, 'Chapelle détruite', [
            FieldPlace::STATE->value => PlaceState::DELETED->value,
            FieldPlace::DELETION_REASON->value => PlaceDeletionReason::DESTROYED->value,
        ]);
        $this->client->loginUser($this->adminUser, 'admin');
        // The token of the deletion form is the same for every place
        $token = $this->client->request('GET', "/admin/places/{$this->place->id}/edit")->filter('#place_deletion__token')->attr('value');

        $this->client->request('POST', "/admin/places/{$deleted->id}/delete", ['place_deletion' => ['reason' => 'duplicate', '_token' => $token]]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#place-deletion-form', 'Cette église est déjà supprimée.');
        self::assertNull($this->reloadedPlace($deleted)->getFieldByNameAndAgent(FieldPlace::STATE, $this->adminUser->agent));
    }

    public function testUnknownPlace(): void
    {
        $this->client->loginUser($this->adminUser, 'admin');
        $this->client->request('POST', '/admin/places/'.Uuid::v7().'/delete');

        self::assertResponseStatusCodeSame(404);
    }

    private function isIndexed(): bool
    {
        $this->searchHelper->refresh(SearchIndex::PLACE);

        return null !== $this->searchHelper->getDocument(SearchIndex::PLACE, (string) $this->place->id);
    }

    private function reloadedPlace(?Place $place = null): Place
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $reloaded = $em->find(Place::class, ($place ?? $this->place)->id);
        self::assertInstanceOf(Place::class, $reloaded);

        return $reloaded;
    }
}
