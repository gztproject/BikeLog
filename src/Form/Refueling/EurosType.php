<?php

namespace App\Form\Refueling;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Range;

/**
 * What a refuelling paid in another currency came to in euros.
 */
final class EurosType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('euros', NumberType::class, [
            'label' => 'label.inEuros',
            'scale' => 2,
            'attr' => ['inputmode' => 'decimal', 'placeholder' => '0.00', 'autocomplete' => 'off'],
            'constraints' => [
                new NotNull(['message' => 'refueling.price_required']),
                new Range(['min' => 0, 'max' => 99999999.99, 'notInRangeMessage' => 'refueling.price_non_negative']),
            ],
        ]);
    }
}
