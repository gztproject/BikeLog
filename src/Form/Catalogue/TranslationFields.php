<?php
namespace App\Form\Catalogue;

use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Intl\Locales;
use Symfony\Component\Validator\Constraints\Length;

/**
 * Adds one optional "name in <language>" field per language of the
 * application. The plain name is the one written in English, or in whatever
 * the administrator prefers; it is shown when a language has no translation.
 */
final class TranslationFields
{
    /**
     *
     * @param FormBuilderInterface $builder
     * @param string $locales the application's locales, separated by "|"
     */
    public static function add(FormBuilderInterface $builder, string $locales): void
    {
        foreach (explode('|', $locales) as $locale) {
            if ($locale === '' || $locale === 'en') {
                continue;
            }

            $builder->add('translation_' . $locale, TextType::class, [
                'property_path' => 'translations[' . $locale . ']',
                'label' => 'label.nameInLanguage',
                'label_translation_parameters' => [
                    '%language%' => Locales::exists($locale) ? Locales::getName($locale, $locale) : $locale,
                ],
                'required' => false,
                'empty_data' => '',
                'constraints' => [new Length(['max' => 255])],
            ]);
        }
    }
}
