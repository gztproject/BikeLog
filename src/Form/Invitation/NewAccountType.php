<?php

namespace App\Form\Invitation;

use App\Entity\User\User;
use App\Invitation\NewAccount;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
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
            ->add('password', RepeatedType::class, [
                'type' => PasswordType::class,
                'invalid_message' => 'account.passwords_differ',
                'options' => ['attr' => ['autocomplete' => 'new-password']],
                'first_options' => ['label' => 'label.password', 'help' => 'help.user.password', 'help_translation_parameters' => ['%least%' => User::MIN_PASSWORD_LENGTH]],
                'second_options' => ['label' => 'label.repeatPassword'],
                'constraints' => [
                    new NotBlank(['message' => 'account.password_required']),
                    new Length([
                        'min' => User::MIN_PASSWORD_LENGTH,
                        'max' => PasswordHasherInterface::MAX_PASSWORD_LENGTH,
                        'minMessage' => 'account.password_too_short',
                        'maxMessage' => 'account.too_long',
                    ]),
                ],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => NewAccount::class]);
    }
}
