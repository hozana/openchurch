<?php

declare(strict_types=1);

namespace App\Tests\Admin\Unit;

use App\Admin\Application\AdminPlaceFields;
use App\Field\Domain\Enum\FieldPlace;
use App\FieldHolder\Place\Domain\Enum\PlaceDeletionReason;
use App\FieldHolder\Place\Domain\Enum\PlaceState;
use App\FieldHolder\Place\Domain\Enum\PlaceType;
use PHPUnit\Framework\TestCase;

final class AdminPlaceFieldsTest extends TestCase
{
    public function testAliasesAreNotDisplayed(): void
    {
        self::assertNotContains(FieldPlace::PARENT_WIKIDATA_IDS, AdminPlaceFields::displayed());
        self::assertContains(FieldPlace::PARENT_COMMUNITIES, AdminPlaceFields::displayed());
    }

    public function testSynchronisedFieldsAndTheDeletionAreReadOnly(): void
    {
        $readOnly = [
            FieldPlace::MESSESINFO_ID,
            FieldPlace::WIKIDATA_ID,
            FieldPlace::WIKIDATA_UPDATED_AT,
            FieldPlace::STATE,
            FieldPlace::DELETION_REASON,
            FieldPlace::REPLACES,
        ];
        foreach ($readOnly as $field) {
            self::assertContains($field, AdminPlaceFields::displayed());
            self::assertFalse(AdminPlaceFields::isEditable($field), $field->value);
        }
    }

    public function testEditableFields(): void
    {
        self::assertSame([
            FieldPlace::NAME,
            FieldPlace::TYPE,
            FieldPlace::IS_PARISH_CHURCH,
            FieldPlace::WEBSITE,
            FieldPlace::CAPACITY,
            FieldPlace::ADDRESS,
            FieldPlace::ZIPCODE,
            FieldPlace::CITY,
            FieldPlace::COUNTRY_CODE,
            FieldPlace::LATITUDE,
            FieldPlace::LONGITUDE,
            FieldPlace::PARENT_COMMUNITIES,
        ], AdminPlaceFields::editable());
    }

    public function testTheCoordinatesAreResetTogether(): void
    {
        self::assertSame([FieldPlace::LATITUDE, FieldPlace::LONGITUDE], AdminPlaceFields::resetTogether(FieldPlace::LATITUDE));
        self::assertSame([FieldPlace::LATITUDE, FieldPlace::LONGITUDE], AdminPlaceFields::resetTogether(FieldPlace::LONGITUDE));
        self::assertSame([FieldPlace::NAME], AdminPlaceFields::resetTogether(FieldPlace::NAME));
    }

    public function testEveryFieldHasItsOwnLabel(): void
    {
        $labels = array_map(AdminPlaceFields::label(...), FieldPlace::cases());

        self::assertSame($labels, array_unique($labels));
    }

    public function testEveryValueOfTheListsHasALabel(): void
    {
        self::assertSame(['church', 'cathedral', 'chapel', 'parishHall', 'abbey', 'crypt'], array_keys(AdminPlaceFields::choiceLabels(FieldPlace::TYPE)));
        self::assertSame('Salle paroissiale', AdminPlaceFields::choiceLabels(FieldPlace::TYPE)[PlaceType::PARISH_HALL->value]);
        self::assertSame(array_column(PlaceState::cases(), 'value'), array_keys(AdminPlaceFields::choiceLabels(FieldPlace::STATE)));
        self::assertSame(array_column(PlaceDeletionReason::cases(), 'value'), array_keys(AdminPlaceFields::choiceLabels(FieldPlace::DELETION_REASON)));
        self::assertSame([], AdminPlaceFields::choiceLabels(FieldPlace::NAME));
    }
}
