<?php

namespace App\Entity\Bike;

use Symfony\Component\Form\FormInterface;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Says so when the odometer of an entry does not fit between the readings
 * recorded on the days before and after it.
 */
final class OdometerRange
{
    /**
     * Whether the day of the entry was understood. When it was not, the command still has the day from before, and
     * the odometer would be judged by that one: a second message about something that is not wrong.
     */
    public static function isDayKnown(ExecutionContextInterface $context, string $field): bool
    {
        $form = $context->getRoot();

        return ! $form instanceof FormInterface || ! $form->has($field) || $form->get($field)->isSynchronized();
    }

    /**
     * @param array{min: int, minDate: ?\DateTimeInterface, max: ?int, maxDate: ?\DateTimeInterface} $bounds from Bike::getOdometerBoundsOn()
     */
    public static function check(ExecutionContextInterface $context, array $bounds, int $odometer): void
    {
        if ($odometer < $bounds['min']) {
            $context->buildViolation($bounds['minDate'] === null ? 'entry.odometer_below_purchase' : 'entry.odometer_below')
                ->setParameter('%minimum%', (string) $bounds['min'])
                ->setParameter('%date%', $bounds['minDate'] === null ? '' : $bounds['minDate']->format('j. n. Y'))
                ->atPath('odometer')
                ->addViolation();

            return;
        }

        if ($bounds['max'] !== null && $odometer > $bounds['max']) {
            $context->buildViolation('entry.odometer_above')
                ->setParameter('%maximum%', (string) $bounds['max'])
                ->setParameter('%date%', $bounds['maxDate']->format('j. n. Y'))
                ->atPath('odometer')
                ->addViolation();
        }
    }
}
