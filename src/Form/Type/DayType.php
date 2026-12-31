<?php

namespace App\Form\Type;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * A day. It is typed and shown as 31. 12. 2026 in both languages, or picked
 * from the calendar of the browser or the phone, which on its own would show
 * the day the way the device does (templates/form/_calendar.html.twig).
 */
class DayType extends AbstractType
{
    /** "05. 01. 2026" is read as well. */
    public const FORMAT = 'd. M. yyyy';

    public const PLACEHOLDER = 'D. M. YYYY';

    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        $view->vars['attr'] += ['placeholder' => self::PLACEHOLDER, 'autocomplete' => 'off'];
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'widget' => 'single_text',
            'html5' => false,
            'format' => self::FORMAT,
        ]);
    }

    public function getParent(): string
    {
        return DateType::class;
    }
}
