<?php

declare(strict_types=1);

namespace App\Admin\Infrastructure\Symfony\Form;

use App\Admin\Application\CommunityLabeler;
use App\Field\Domain\Enum\FieldCommunity;
use App\Field\Domain\Enum\FieldPlace;
use App\Field\Domain\Model\Field;
use BackedEnum;
use LogicException;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * The values an admin gives to the fields of a parish or of a place: a row per editable field, holding the value and
 * its explanation. The subclasses get the names of the fields, as given by editableFields().
 */
abstract class AdminFieldsType extends AbstractType
{
    /** Tightens the inner rows (value, explanation) of a field, which EasyAdmin would space like rows */
    protected const array INNER_ROW_ATTR = ['class' => 'pb-2'];

    private const array LAST_INNER_ROW_ATTR = ['class' => 'pb-0'];

    /**
     * A subclass declaring its own constructor must call this one, which gets the labeler injected.
     */
    public function __construct(
        private readonly CommunityLabeler $communityLabeler,
    ) {
    }

    /**
     * @return list<FieldCommunity|FieldPlace>
     */
    abstract protected function editableFields(): array;

    abstract protected function label(string $name): string;

    /**
     * Adds the input of the value to the row of a field which isn't a relation.
     */
    abstract protected function addValue(FormBuilderInterface $field, string $name, bool $required): void;

    /**
     * The communities a relation field points to, through an autocomplete. Null if the field is not a relation.
     *
     * @param array<string, mixed> $options
     *
     * @return array{multiple: bool, url: string, help: ?string, withParent: bool}|null
     */
    abstract protected function relation(string $name, array $options): ?array;

    abstract protected function requiredNameMessage(): string;

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        foreach ($this->editableFields() as $name) {
            $required = $options['require_name'] && in_array($name, [FieldCommunity::NAME, FieldPlace::NAME], true);
            $field = $builder->create($name->value, FormType::class, [
                'label' => $this->label($name->value),
                // The row has no input of its own: this only drives the required marker of its label
                'required' => $required,
            ]);

            $relation = $this->relation($name->value, $options);
            if (null !== $relation) {
                // The selectable communities come from the autocomplete: only the selected ones are known, on
                // display as well as on submit
                $addChoice = fn (FormEvent $event) => $this->addCommunityChoice($event->getForm(), $event->getData(), $relation);
                $field->addEventListener(FormEvents::PRE_SET_DATA, $addChoice);
                $field->addEventListener(FormEvents::PRE_SUBMIT, $addChoice);
            } else {
                $this->addValue($field, $name->value, $required);
            }

            $field->add('explanation', TextType::class, [
                'label' => false,
                'required' => false,
                'row_attr' => self::LAST_INNER_ROW_ATTR,
                'attr' => ['placeholder' => 'Source ou justification (publique, optionnelle)'],
            ]);
            $builder->add($field);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('parish_autocomplete_url');
        $resolver->setAllowedTypes('parish_autocomplete_url', 'string');
        // Whether the name must be given, as when creating a parish or a place
        $resolver->setDefault('require_name', false);
        $resolver->setAllowedTypes('require_name', 'bool');
    }

    /**
     * The options common to the inputs of the values.
     *
     * @return array<string, mixed>
     */
    protected static function valueOptions(bool $required): array
    {
        return ['label' => false, 'required' => $required, 'row_attr' => self::INNER_ROW_ATTR];
    }

    /**
     * Adds a text input, limited to the length of a field value, and required if asked.
     *
     * @param list<Constraint> $constraints the constraints specific to the field, checked after the common ones
     */
    protected function addText(FormBuilderInterface $field, bool $required, array $constraints = []): void
    {
        $common = [new Length(max: Field::STRING_MAX_LENGTH)];
        if ($required) {
            $common[] = new NotBlank(message: $this->requiredNameMessage());
        }

        $field->add('value', TextType::class, self::valueOptions($required) + ['constraints' => [...$common, ...$constraints]]);
    }

    /**
     * @param class-string<BackedEnum>  $enumClass
     * @param array<string|int, string> $labels    the labels of the values, which are displayed as such otherwise
     */
    protected static function addEnumChoice(FormBuilderInterface $field, string $enumClass, bool $required, array $labels = []): void
    {
        $choices = [];
        foreach ($enumClass::cases() as $case) {
            $choices[$labels[$case->value] ?? (string) $case->value] = $case->value;
        }

        $field->add('value', ChoiceType::class, self::valueOptions($required) + [
            'choices' => $choices,
            'placeholder' => '—',
        ]);
    }

    /**
     * @param array<string, mixed> $options
     */
    protected static function url(array $options, string $option): string
    {
        $url = $options[$option] ?? null;

        return is_string($url) ? $url : throw new LogicException(sprintf('The %s option is missing.', $option));
    }

    /**
     * Adds (or replaces) the value of a community field, autocompleted through the search index.
     *
     * @param array{multiple: bool, url: string, help: ?string, withParent: bool} $relation
     */
    private function addCommunityChoice(FormInterface $form, mixed $data, array $relation): void
    {
        $value = is_array($data) ? $data['value'] ?? null : null;
        $ids = array_values(array_filter(is_array($value) ? $value : [$value], is_string(...)));
        $labels = $this->communityLabeler->labels($ids, withParent: $relation['withParent']);

        $form->add('value', ChoiceType::class, [
            'label' => false,
            'required' => false,
            'row_attr' => self::INNER_ROW_ATTR,
            'help' => $relation['help'],
            'multiple' => $relation['multiple'],
            'placeholder' => $relation['multiple'] ? null : '—',
            'choice_loader' => new CommunityIdChoiceLoader(array_keys($labels)),
            'choice_label' => static fn (string $id): string => $labels[$id] ?? $id,
            'attr' => [
                'data-ea-widget' => 'ea-autocomplete',
                'data-ea-autocomplete-endpoint-url' => $relation['url'],
            ],
        ]);
    }
}
