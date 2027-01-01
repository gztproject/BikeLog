<?php

namespace App\Form\Type;

use App\Entity\User\User;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * A password somebody chooses for themselves, typed twice.
 */
final class NewPasswordType extends AbstractType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'type' => PasswordType::class,
            'invalid_message' => 'account.passwords_differ',
            'options' => ['attr' => ['autocomplete' => 'new-password']],
            'first_options' => ['label' => 'label.password', 'help' => 'help.user.password', 'help_translation_parameters' => ['%least%' => User::MIN_PASSWORD_LENGTH]],
            'second_options' => ['label' => 'label.repeatPassword'],
            'constraints' => [
                new NotBlank(message: 'account.password_required'),
                new Length(
                    min: User::MIN_PASSWORD_LENGTH,
                    max: PasswordHasherInterface::MAX_PASSWORD_LENGTH,
                    minMessage: 'account.password_too_short',
                    maxMessage: 'account.too_long',
                ),
            ],
        ]);
    }

    public function getParent(): string
    {
        return RepeatedType::class;
    }
}
