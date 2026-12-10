<?php

declare(strict_types=1);

namespace App\Tests\Admin\Integration;

use App\Admin\Application\AdminCommunityFields;
use App\Admin\Infrastructure\Symfony\Form\CommunityFieldsType;
use App\Field\Domain\Enum\FieldCommunity;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

final class CommunityFieldsTypeTest extends KernelTestCase
{
    /**
     * A field holding communities which CommunityFieldsType::relation() misses has no input, and breaks the form.
     */
    public function testEveryEditableFieldHasAnInput(): void
    {
        $form = self::form(requireName: false);

        foreach (AdminCommunityFields::editable() as $field) {
            self::assertTrue($form->get($field->value)->has('value'), $field->value);
            self::assertTrue($form->get($field->value)->has('explanation'), $field->value);
        }
    }

    public function testTheCommonConstraintsComeFirst(): void
    {
        self::assertSame([Length::class, Email::class], self::constraints(self::form(requireName: false), FieldCommunity::CONTACT_EMAIL));
        self::assertSame([Length::class, NotBlank::class], self::constraints(self::form(requireName: true), FieldCommunity::NAME));
    }

    private static function form(bool $requireName): FormInterface
    {
        return self::getContainer()->get(FormFactoryInterface::class)->create(CommunityFieldsType::class, null, [
            'parish_autocomplete_url' => '/admin/parishes',
            'diocese_autocomplete_url' => '/admin/dioceses',
            'require_name' => $requireName,
        ]);
    }

    /**
     * @return list<string> the classes of the constraints, in their order
     */
    private static function constraints(FormInterface $form, FieldCommunity $field): array
    {
        $constraints = $form->get($field->value)->get('value')->getConfig()->getOption('constraints');
        self::assertIsArray($constraints);

        return array_values(array_map(get_debug_type(...), $constraints));
    }
}
