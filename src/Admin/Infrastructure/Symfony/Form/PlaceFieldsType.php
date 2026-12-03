<?php

declare(strict_types=1);

namespace App\Admin\Infrastructure\Symfony\Form;

use App\Admin\Application\AdminPlaceFields;
use App\Field\Domain\Enum\FieldPlace;
use App\FieldHolder\Place\Domain\Model\Place;
use BackedEnum;
use Doctrine\DBAL\Types\Types;
use LogicException;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CountryType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\FormBuilderInterface;

final class PlaceFieldsType extends AdminFieldsType
{
    private const string PARISHES_HELP = "Vider la liste retire la valeur admin : l'église reprend alors les paroisses données par les autres agents.";

    private const string POSITION_HELP = "En degrés décimaux. Sur OpenStreetMap, un clic droit sur l'église puis « Afficher l'adresse » donne ses coordonnées.";

    protected function editableFields(): array
    {
        return AdminPlaceFields::editable();
    }

    protected function label(string $name): string
    {
        return AdminPlaceFields::label(FieldPlace::from($name));
    }

    protected function requiredNameMessage(): string
    {
        return 'Ce champ est obligatoire pour créer une église.';
    }

    protected function relation(string $name, array $options): ?array
    {
        $name = FieldPlace::from($name);
        if (FieldPlace::PARENT_COMMUNITIES !== $name) {
            return null;
        }

        return [
            'multiple' => true,
            'url' => self::url($options, 'parish_autocomplete_url'),
            'help' => self::PARISHES_HELP,
            'withParent' => true,
        ];
    }

    protected function addValue(FormBuilderInterface $field, string $name, bool $required): void
    {
        $name = FieldPlace::from($name);
        $type = $name->getType();
        if (FieldPlace::COUNTRY_CODE === $name) {
            $field->add('value', CountryType::class, self::valueOptions($required) + ['placeholder' => '—']);
        } elseif (FieldPlace::IS_PARISH_CHURCH === $name) {
            $field->add('value', ChoiceType::class, self::valueOptions($required) + ['choices' => ['Oui' => true, 'Non' => false], 'placeholder' => '—']);
        } elseif (Types::FLOAT === $type) {
            $bound = FieldPlace::LATITUDE === $name ? Place::MAX_LATITUDE : Place::MAX_LONGITUDE;
            $field->add('value', NumberType::class, self::valueOptions($required) + [
                'html5' => true,
                'help' => FieldPlace::LATITUDE === $name ? self::POSITION_HELP : null,
                'attr' => ['min' => -$bound, 'max' => $bound, 'step' => 'any'],
            ]);
        } elseif (Types::STRING === $type) {
            $this->addText($field, $required);
        } elseif (enum_exists($type) && is_subclass_of($type, BackedEnum::class)) {
            self::addEnumChoice($field, $type, $required, AdminPlaceFields::choiceLabels($name));
        } else {
            throw new LogicException(sprintf('No admin form type for field %s of type %s.', $name->value, $type));
        }
    }
}
