<?php

namespace App\Form\Invitation;

use App\Form\Type\NewPasswordType;
use App\Invitation\NewAccount;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * The account of somebody who was invited.
 */
final class NewAccountType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $name = static fn (string $message): array => [
            new NotBlank(['message' => $message, 'normalizer' => 'trim']),
            new Length(['max' => 255, 'maxMessage' => 'account.too_long']),
        ];

        $builder
            ->add('username', TextType::class, [
                'label' => 'label.username',
                'attr' => ['maxlength' => 255, 'autocomplete' => 'username', 'autocapitalize' => 'none', 'spellcheck' => 'false'],
                'constraints' => $name('account.username_required'),
            ])
            ->add('firstName', TextType::class, [
                'label' => 'label.firstname',
                'attr' => ['maxlength' => 255, 'autocomplete' => 'given-name'],
                'constraints' => $name('account.first_name_required'),
            ])
            ->add('lastName', TextType::class, [
                'label' => 'label.lastname',
                'attr' => ['maxlength' => 255, 'autocomplete' => 'family-name'],
                'constraints' => $name('account.last_name_required'),
            ])
            ->add('password', NewPasswordType::class);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => NewAccount::class]);
    }
}
