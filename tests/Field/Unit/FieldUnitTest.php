<?php

declare(strict_types=1);

namespace App\Tests\Field\Unit;

use App\Field\Domain\Enum\FieldCommunity;
use App\Field\Domain\Enum\FieldPlace;
use App\Field\Domain\Model\Field;
use App\FieldHolder\Place\Domain\Enum\PlaceType;
use App\Tests\Field\DummyFactory\DummyFieldFactory;
use App\Tests\FieldHolder\Community\DummyFactory\DummyCommunityFactory;
use App\Tests\FieldHolder\Place\DummyFactory\DummyPlaceFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Zenstruck\Foundry\Test\Factories;

final class FieldUnitTest extends KernelTestCase
{
    use Factories;

    private ValidatorInterface $validator;

    protected function setUp(): void
    {
        $this->validator = self::getContainer()->get(ValidatorInterface::class);
    }

    public function testDefineCommunityOrPlace(): void
    {
        $field = DummyFieldFactory::new()->withoutPersisting()->create([
            'community' => DummyCommunityFactory::new()->withoutPersisting()->create(),
            'name' => FieldCommunity::NAME->value,
        ]);
        $violations = $this->validator->validate($field);
        self::assertCount(0, $violations);

        $field = DummyFieldFactory::new()->withoutPersisting()->create([
            'community' => DummyCommunityFactory::new()->withoutPersisting()->create(),
            'place' => DummyPlaceFactory::new()->withoutPersisting()->create(),
            'name' => FieldCommunity::NAME->value,
        ]);
        $violations = $this->validator->validate($field);
        self::assertCount(1, $violations);
        self::assertSame('Field must be attached to a community or a place, not none, not both', $violations->get(0)->getMessage());

        DummyFieldFactory::new()->withoutPersisting()->create([
            'name' => FieldCommunity::NAME->value,
        ]);
        self::assertCount(1, $violations);
        self::assertSame('Field must be attached to a community or a place, not none, not both', $violations->get(0)->getMessage());
    }

    public function testDefineWrongType(): void
    {
        $field = DummyFieldFactory::new()->withoutPersisting()->create([
            'community' => DummyCommunityFactory::new()->withoutPersisting()->create(),
            'name' => 'toto',
        ]);
        $violations = $this->validator->validate($field);
        self::assertCount(1, $violations);
        self::assertSame('Field toto is not acceptable', $violations->get(0)->getMessage());

        $field = DummyFieldFactory::new()->withoutPersisting()->create([
            'place' => DummyPlaceFactory::new()->withoutPersisting()->create(),
            'name' => 'toto',
        ]);
        $violations = $this->validator->validate($field);
        self::assertCount(1, $violations);
        self::assertSame('Field toto is not acceptable', $violations->get(0)->getMessage());
    }

    public function testNotInsertCommunitiesInReplacesField(): void
    {
        $field = DummyFieldFactory::new()->withoutPersisting()->create([
            'community' => DummyCommunityFactory::new()->withoutPersisting()->create(),
            'name' => FieldCommunity::REPLACES->value,
            'value' => DummyCommunityFactory::new()->withoutPersisting()->create(),
        ]);
        $violations = $this->validator->validate($field);

        self::assertCount(1, $violations);
        self::assertSame('Field replaces expected value of type Community[]', $violations->get(0)->getMessage());

        $field = DummyFieldFactory::new()->withoutPersisting()->create([
            'community' => DummyCommunityFactory::new()->withoutPersisting()->create(),
            'name' => FieldCommunity::REPLACES->value,
            'value' => [DummyPlaceFactory::new()->withoutPersisting()->create()],
        ]);
        $violations = $this->validator->validate($field);
        self::assertSame('Field replaces expected value of type Community[]', $violations->get(0)->getMessage());
    }

    public function testACommunityCannotBeReplacedBySeveralOnes(): void
    {
        $replaced = DummyCommunityFactory::new()->withoutPersisting()->create();
        $replacing = DummyFieldFactory::new()->withoutPersisting()->create([
            'community' => DummyCommunityFactory::new()->withoutPersisting()->create(),
            'name' => FieldCommunity::REPLACES->value,
            'value' => [$replaced],
        ]);
        $replaced->fieldsAsCommunitiesVal->add($replacing);

        $alsoReplacing = DummyFieldFactory::new()->withoutPersisting()->create([
            'community' => DummyCommunityFactory::new()->withoutPersisting()->create(),
            'name' => FieldCommunity::REPLACES->value,
            'value' => [$replaced],
        ]);
        $violations = $this->validator->validate($alsoReplacing);
        self::assertCount(1, $violations);
        self::assertStringEndsWith('is already replaced by another community: a community is replaced by a single one.', (string) $violations->get(0)->getMessage());

        // The community already replacing it can still edit its own field
        self::assertCount(0, $this->validator->validate($replacing));
    }

    public function testCoordinatesAreInDegrees(): void
    {
        $place = DummyPlaceFactory::new()->withoutPersisting()->create();
        $field = static fn (FieldPlace $name, float $value): Field => DummyFieldFactory::new()->withoutPersisting()->create(['place' => $place, 'name' => $name->value, 'value' => $value]);

        self::assertCount(0, $this->validator->validate($field(FieldPlace::LATITUDE, -90.0)));
        self::assertCount(0, $this->validator->validate($field(FieldPlace::LONGITUDE, 180.0)));
        self::assertSame('Field latitude must be a number of degrees between -90 and 90', $this->validator->validate($field(FieldPlace::LATITUDE, 90.5))->get(0)->getMessage());
        self::assertSame('Field longitude must be a number of degrees between -180 and 180', $this->validator->validate($field(FieldPlace::LONGITUDE, -181.0))->get(0)->getMessage());
    }

    public function testNotInsertPlacesInReplacesField(): void
    {
        $field = DummyFieldFactory::new()->withoutPersisting()->create([
            'place' => DummyPlaceFactory::new()->withoutPersisting()->create(),
            'name' => FieldPlace::REPLACES->value,
            'value' => DummyPlaceFactory::new()->withoutPersisting()->create(),
        ]);
        $violations = $this->validator->validate($field);

        self::assertCount(1, $violations);
        self::assertSame('Field replaces expected value of type Place[]', $violations->get(0)->getMessage());

        $field = DummyFieldFactory::new()->withoutPersisting()->create([
            'place' => DummyPlaceFactory::new()->withoutPersisting()->create(),
            'name' => FieldPlace::REPLACES->value,
            'value' => [DummyCommunityFactory::new()->withoutPersisting()->create()],
        ]);
        $violations = $this->validator->validate($field);
        self::assertSame('Field replaces expected value of type Place[]', $violations->get(0)->getMessage());
    }

    public function testReadsThePlacesAPlaceReplaces(): void
    {
        $replaced = DummyPlaceFactory::new()->withoutPersisting()->create();
        $field = new Field();
        $field->place = DummyPlaceFactory::new()->withoutPersisting()->create();
        $field->name = FieldPlace::REPLACES->value;
        $field->value = [$replaced];
        $field->applyValue();

        self::assertSame([$replaced], $field->getValue());
    }

    public function testShouldFailIfValueNotInArray(): void
    {
        $field = DummyFieldFactory::new()->withoutPersisting()->create([
            'place' => DummyPlaceFactory::new()->withoutPersisting()->create(),
            'name' => FieldPlace::TYPE->value,
            'value' => 'toto',
        ]);
        $violations = $this->validator->validate($field);

        self::assertCount(1, $violations);
        self::assertSame(sprintf('Field type does not accept value toto (accepted values: %s)', implode(', ', array_column(PlaceType::cases(), 'value'))), $violations->get(0)->getMessage());
    }

    public function testABooleanFieldOnlyAcceptsBooleans(): void
    {
        $field = DummyFieldFactory::new()->withoutPersisting()->create([
            'place' => DummyPlaceFactory::new()->withoutPersisting()->create(),
            'name' => FieldPlace::IS_PARISH_CHURCH->value,
            'value' => 'yes',
        ]);
        $violations = $this->validator->validate($field);

        self::assertCount(1, $violations);
        self::assertSame('Field isParishChurch expected value of type boolean', $violations->get(0)->getMessage());

        $field->value = 1;
        self::assertCount(1, $this->validator->validate($field));

        $field->value = true;
        self::assertCount(0, $this->validator->validate($field));
    }

    public function testFalseIsABooleanValue(): void
    {
        $field = new Field();
        $field->place = DummyPlaceFactory::new()->withoutPersisting()->create();
        $field->name = FieldPlace::IS_PARISH_CHURCH->value;
        $field->value = false;
        $field->applyValue();

        self::assertSame('boolVal', Field::getPropertyName(FieldPlace::IS_PARISH_CHURCH));
        self::assertFalse($field->boolVal);
        self::assertFalse($field->getValue());
    }
}
