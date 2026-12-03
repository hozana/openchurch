<?php

declare(strict_types=1);

namespace App\Tests\Admin\Unit;

use App\Admin\Application\AdminPlaceFields;
use App\Field\Domain\Enum\FieldPlace;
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
}
