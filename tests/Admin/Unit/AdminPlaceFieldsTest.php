<?php

declare(strict_types=1);

namespace App\Tests\Admin\Unit;

use App\Admin\Application\AdminPlaceFields;
use App\Field\Domain\Enum\FieldPlace;
use App\FieldHolder\Place\Domain\Enum\PlaceDeletionReason;
use App\FieldHolder\Place\Domain\Enum\PlaceState;
use App\FieldHolder\Place\Domain\Enum\PlaceType;
use BackedEnum;
use PHPUnit\Framework\TestCase;

final class AdminPlaceFieldsTest extends TestCase
{
    public function testAliasesAreNotDisplayed(): void
    {
        self::assertNotContains(FieldPlace::PARENT_WIKIDATA_IDS, AdminPlaceFields::displayed());
        self::assertContains(FieldPlace::PARENT_COMMUNITIES, AdminPlaceFields::displayed());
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

    public function testSynchronisedFieldsAndTheStateAreReadOnly(): void
    {
        foreach ([FieldPlace::MESSESINFO_ID, FieldPlace::WIKIDATA_ID, FieldPlace::STATE, FieldPlace::DELETION_REASON, FieldPlace::REPLACES] as $field) {
            self::assertContains($field, AdminPlaceFields::displayed());
            self::assertFalse(AdminPlaceFields::isEditable($field), $field->value);
        }
        self::assertTrue(AdminPlaceFields::isEditable(FieldPlace::NAME));
    }

    public function testEveryFieldHasALabel(): void
    {
        $labels = array_map(AdminPlaceFields::label(...), FieldPlace::cases());

        self::assertNotContains('', $labels);
        self::assertSame($labels, array_values(array_unique($labels)));
    }

    public function testEveryValueOfTheListsHasALabel(): void
    {
        self::assertSame(self::values(PlaceType::cases()), array_keys(AdminPlaceFields::choiceLabels(FieldPlace::TYPE)));
        self::assertSame(self::values(PlaceState::cases()), array_keys(AdminPlaceFields::choiceLabels(FieldPlace::STATE)));
        self::assertSame(self::values(PlaceDeletionReason::cases()), array_keys(AdminPlaceFields::choiceLabels(FieldPlace::DELETION_REASON)));
        self::assertSame('Église', AdminPlaceFields::choiceLabels(FieldPlace::TYPE)[PlaceType::CHURCH->value]);
        self::assertSame([], AdminPlaceFields::choiceLabels(FieldPlace::NAME));
    }

    /**
     * @param list<BackedEnum> $cases
     *
     * @return list<int|string>
     */
    private static function values(array $cases): array
    {
        return array_map(static fn (BackedEnum $case): int|string => $case->value, $cases);
    }
}
