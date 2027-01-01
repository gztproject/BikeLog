<?php

namespace App\Form\Workshop;

use App\Entity\Workshop\CreateWorkshopCommand;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * A workshop is a place with a name.
 */
final class WorkshopType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('name', TextType::class, [
            'label' => 'label.workshop.name',
            'attr' => ['maxlength' => 255, 'autocomplete' => 'off'],
            'constraints' => [
                new NotBlank(['message' => 'workshop.name_required', 'normalizer' => 'trim']),
                new Length(['max' => 255, 'maxMessage' => 'workshop.name_too_long']),
            ],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => CreateWorkshopCommand::class]);
    }
}
