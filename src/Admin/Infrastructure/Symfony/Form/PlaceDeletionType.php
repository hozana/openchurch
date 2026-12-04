<?php

declare(strict_types=1);

namespace App\Admin\Infrastructure\Symfony\Form;

use App\Admin\Application\AdminPlaceFields;
use App\Field\Domain\Enum\FieldPlace;
use App\FieldHolder\Place\Domain\Enum\PlaceDeletionReason;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * The deletion of a place: its reason is mandatory, as for the agents of the API.
 */
final class PlaceDeletionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $labels = AdminPlaceFields::choiceLabels(FieldPlace::DELETION_REASON);

        $builder
            ->add('reason', EnumType::class, [
                'class' => PlaceDeletionReason::class,
                'label' => AdminPlaceFields::label(FieldPlace::DELETION_REASON),
                'choice_label' => static fn (PlaceDeletionReason $reason): string => $labels[$reason->value] ?? $reason->value,
                'placeholder' => '—',
                'constraints' => [new NotNull(message: 'Un motif de suppression est obligatoire.')],
            ])
            ->add('explanation', TextType::class, [
                'label' => 'Explication',
                'required' => false,
                'attr' => ['placeholder' => 'Source ou justification (publique, optionnelle)'],
            ])
        ;
    }
}
