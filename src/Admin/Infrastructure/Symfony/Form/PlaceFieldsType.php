<?php

declare(strict_types=1);

namespace App\Admin\Infrastructure\Symfony\Form;

use App\Admin\Application\AdminPlaceFields;
use App\Field\Domain\Enum\FieldCommunity;
use App\Field\Domain\Enum\FieldPlace;
use App\FieldHolder\Place\Domain\Model\Place;
use BackedEnum;
use Doctrine\DBAL\Types\Types;
use LogicException;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\CountryType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\FormBuilderInterface;

final class PlaceFieldsType extends AdminFieldsType
{
    private const string PARISH_CHURCH_HELP = 'Une paroisse a une seule église paroissiale. En édition, la case montre la valeur retenue : la laisser telle quelle ne crée pas de valeur admin.';

    private const string PARISHES_HELP = 'Vider la liste retire la valeur admin : le lieu reprend alors les paroisses données par les autres agents.';

    private const string POSITION_HELP = "En degrés décimaux. Sur OpenStreetMap, un clic droit sur le lieu puis « Afficher l'adresse » donne ses coordonnées.";

    protected function editableFields(): array
    {
        return AdminPlaceFields::editable();
    }

    protected function label(FieldCommunity|FieldPlace $name): string
    {
        return $name instanceof FieldPlace ? AdminPlaceFields::label($name) : throw self::notAPlaceField($name);
    }

    protected function requiredNameMessage(): string
    {
        return 'Ce champ est obligatoire pour créer un lieu.';
    }

    protected function relation(FieldCommunity|FieldPlace $name, array $options): ?array
    {
        if (FieldPlace::PARENT_COMMUNITIES !== $name) {
            return null;
        }

        $url = $options['parish_autocomplete_url'] ?? null;

        return [
            'multiple' => true,
            'url' => is_string($url) ? $url : throw new LogicException('The parish_autocomplete_url option is missing.'),
            'help' => self::PARISHES_HELP,
            'withParent' => true,
        ];
    }

    protected function addValue(FormBuilderInterface $field, FieldCommunity|FieldPlace $name, bool $required, array $options): void
    {
        if (!$name instanceof FieldPlace) {
            throw self::notAPlaceField($name);
        }

        $type = $name->getType();
        if (FieldPlace::COUNTRY_CODE === $name) {
            $field->add('value', CountryType::class, self::valueOptions($required) + ['placeholder' => '—']);
        } elseif (FieldPlace::IS_PARISH_CHURCH === $name) {
            $field->add('value', CheckboxType::class, ['label' => "C'est l'église paroissiale de sa paroisse", 'required' => false, 'help' => self::PARISH_CHURCH_HELP, 'row_attr' => self::INNER_ROW_ATTR]);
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

    private static function notAPlaceField(FieldCommunity $name): LogicException
    {
        return new LogicException(sprintf('Field %s is not a field of places.', $name->value));
    }
}
