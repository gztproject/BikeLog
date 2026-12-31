<?php

namespace App\Form\User;

use App\Entity\User\User;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;

/**
 * What a user wants to get by email, and in which language.
 */
class EmailSettingsType extends AbstractType
{
    /** Each language under its own name, as a reader of it would look for it. */
    private const LANGUAGES = ['en' => 'English', 'sl' => 'Slovenščina'];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        foreach (['emailReminders', 'emailMonthlyOverview', 'emailYearlyOverview'] as $setting) {
            $builder->add($setting, CheckboxType::class, [
                'label' => 'label.'.$setting,
                'required' => false,
            ]);
        }

        $choices = [];
        foreach (User::LOCALES as $locale) {
            $choices[self::LANGUAGES[$locale] ?? $locale] = $locale;
        }

        $builder->add('locale', ChoiceType::class, [
            'label' => 'label.emailLanguage',
            'choices' => $choices,
            'choice_translation_domain' => false,
        ]);
    }
}
