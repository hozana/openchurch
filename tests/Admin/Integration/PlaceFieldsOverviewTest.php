<?php

declare(strict_types=1);

namespace App\Tests\Admin\Integration;

use App\Admin\Application\AdminPlaceFields;
use App\Admin\Application\AgentValue;
use App\Admin\Application\CommunityLabeler;
use App\Admin\Application\FieldOverview;
use App\Admin\Application\PlaceFieldsOverview;
use App\Admin\Application\PlaceLabeler;
use App\Field\Domain\Enum\FieldPlace;
use App\FieldHolder\Place\Domain\Repository\PlaceRepositoryInterface;
use App\Tests\Agent\DummyFactory\DummyAgentFactory;
use App\Tests\FieldHolder\Community\DummyFactory\DummyCommunityFactory;
use App\Tests\FieldHolder\Place\DummyFactory\DummyPlaceFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;

final class PlaceFieldsOverviewTest extends KernelTestCase
{
    use Factories;

    public function testEveryDisplayedFieldIsOverviewed(): void
    {
        $scraper = DummyAgentFactory::createOne(['name' => 'scraper']);
        $adminAgent = DummyAgentFactory::createOne(['name' => 'admin']);
        $place = DummyPlaceFactory::scraped($scraper, 'Église Saint-Georges', [
            FieldPlace::IS_PARISH_CHURCH->value => true,
            FieldPlace::PARENT_COMMUNITIES->value => [DummyCommunityFactory::parish('Paroisse Saint-Jean')],
        ]);

        $overviews = [];
        foreach ($this->overview()->build($place, $adminAgent) as $overview) {
            $overviews[$overview->name->value] = $overview;
        }

        self::assertSame(array_map(static fn (FieldPlace $field): string => $field->value, AdminPlaceFields::displayed()), array_keys($overviews));
        self::assertSame(['Église Saint-Georges'], self::values($overviews[FieldPlace::NAME->value]));
        self::assertSame('Nom', $overviews[FieldPlace::NAME->value]->label);
        self::assertTrue($overviews[FieldPlace::NAME->value]->editable);
        self::assertFalse($overviews[FieldPlace::NAME->value]->hasAdminValue());
        self::assertSame(['oui'], self::values($overviews[FieldPlace::IS_PARISH_CHURCH->value]));
        // The parishes are shown by their names
        self::assertSame(['Paroisse Saint-Jean'], self::values($overviews[FieldPlace::PARENT_COMMUNITIES->value]));
        self::assertFalse($overviews[FieldPlace::STATE->value]->editable);
        self::assertSame([], self::values($overviews[FieldPlace::WEBSITE->value]));
    }

    private function overview(): PlaceFieldsOverview
    {
        $container = self::getContainer();

        return new PlaceFieldsOverview(
            $container->get(CommunityLabeler::class),
            new PlaceLabeler($container->get(PlaceRepositoryInterface::class)),
        );
    }

    /**
     * @return list<string>
     */
    private static function values(FieldOverview $overview): array
    {
        return array_map(static fn (AgentValue $value): string => $value->value, $overview->values);
    }
}
