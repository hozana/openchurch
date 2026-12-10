<?php

declare(strict_types=1);

namespace App\Admin\Infrastructure\Symfony\Form;

use App\Admin\Application\AdminCommunityFields;
use App\Field\Domain\Enum\FieldCommunity;
use App\FieldHolder\Community\Domain\Enum\CommunityState;
use BackedEnum;
use Doctrine\DBAL\Types\Types;
use LogicException;
use Symfony\Component\Form\Extension\Core\Type\CountryType;
use Symfony\Component\Form\Extension\Core\Type\TimezoneType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Email;

final class CommunityFieldsType extends AdminFieldsType
{
    private const array CHOICE_LABELS = [
        'active' => 'Active',
        'deleted' => 'Supprimée',
        'garbage' => 'Donnée erronée',
        'duplicate' => 'Doublon',
        'dissolved' => 'Dissoute',
    ];

    private const string REPLACES_HELP = "Les paroisses sélectionnées sont supprimées (motif : dissoute) à l'enregistrement. Retirer une paroisse de la liste la réactive.";

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        parent::buildForm($builder, $options);
        $builder->addEventListener(FormEvents::POST_SUBMIT, self::requireDeletionReason(...));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        parent::configureOptions($resolver);
        $resolver->setRequired('diocese_autocomplete_url');
        $resolver->setAllowedTypes('diocese_autocomplete_url', 'string');
    }

    protected function editableFields(): array
    {
        return AdminCommunityFields::editable();
    }

    protected function label(string $name): string
    {
        return AdminCommunityFields::label(FieldCommunity::from($name));
    }

    protected function requiredNameMessage(): string
    {
        return 'Ce champ est obligatoire pour créer une paroisse.';
    }

    protected function relation(string $name, array $options): ?array
    {
        $name = FieldCommunity::from($name);

        // Every editable field holding communities must be listed here: addValue() has no input for them, and
        // CommunityFieldsTypeTest builds the form for every editable field
        return match ($name) {
            FieldCommunity::PARENT_COMMUNITY_ID => ['multiple' => false, 'url' => self::url($options, 'diocese_autocomplete_url'), 'help' => null, 'withParent' => false],
            FieldCommunity::REPLACES => ['multiple' => true, 'url' => self::url($options, 'parish_autocomplete_url'), 'help' => self::REPLACES_HELP, 'withParent' => true],
            default => null,
        };
    }

    protected function addValue(FormBuilderInterface $field, string $name, bool $required): void
    {
        $name = FieldCommunity::from($name);
        $type = $name->getType();
        if (FieldCommunity::CONTACT_COUNTRY_CODE === $name) {
            $field->add('value', CountryType::class, self::valueOptions($required) + ['placeholder' => '—']);
        } elseif (FieldCommunity::TIMEZONE === $name) {
            $field->add('value', TimezoneType::class, self::valueOptions($required) + ['placeholder' => '—']);
        } elseif (Types::STRING === $type) {
            $this->addText($field, $required, FieldCommunity::CONTACT_EMAIL === $name ? [new Email()] : []);
        } elseif (enum_exists($type) && is_subclass_of($type, BackedEnum::class)) {
            self::addEnumChoice($field, $type, $required, self::CHOICE_LABELS);
        } else {
            throw new LogicException(sprintf('No admin form type for field %s of type %s.', $name->value, $type));
        }
    }

    private static function requireDeletionReason(FormEvent $event): void
    {
        $form = $event->getForm();
        $state = $form->get(FieldCommunity::STATE->value)->get('value')->getData();
        $reason = $form->get(FieldCommunity::DELETION_REASON->value)->get('value');
        if (CommunityState::DELETED->value === $state && null === $reason->getData()) {
            $reason->addError(new FormError('Un motif de suppression est obligatoire pour une paroisse supprimée.'));
        }
    }
}
