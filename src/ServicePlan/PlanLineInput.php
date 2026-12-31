<?php
namespace App\ServicePlan;

use App\Entity\ServicePlan\PlanLineCommand;
use App\Entity\Task\Task;
use Symfony\Component\HttpFoundation\ParameterBag;

/**
 * Reads one plan line (distance, months, notes) from a submitted form.
 */
final class PlanLineInput
{
    public const MAX_DISTANCE = 1000000;

    public const MAX_MONTHS = 600;

    public const MAX_NOTES = 1024;

    /**
     *
     * @param ParameterBag $input
     * @param Task $task
     * @return array [PlanLineCommand|null, string|null] the line, or the message key saying what is wrong with it
     */
    public static function read(ParameterBag $input, Task $task): array
    {
        $distance = self::wholeNumber($input->get('distance'));
        $months = self::wholeNumber($input->get('months'));
        $notes = trim((string) $input->get('notes', ''));

        if ($distance === false || $months === false) {
            return [null, 'flash.servicePlan.intervalInvalid'];
        }

        if ($distance === null && $months === null) {
            return [null, 'flash.servicePlan.intervalRequired'];
        }

        if (($distance ?? 0) > self::MAX_DISTANCE || ($months ?? 0) > self::MAX_MONTHS) {
            return [null, 'flash.servicePlan.intervalTooLong'];
        }

        if (mb_strlen($notes) > self::MAX_NOTES) {
            return [null, 'flash.servicePlan.notesTooLong'];
        }

        $command = new PlanLineCommand();
        $command->task = $task;
        $command->distance = $distance;
        $command->months = $months;
        $command->notes = $notes;

        return [$command, null];
    }

    /**
     *
     * @param mixed $value
     * @return int|null|false the number, null when left empty or zero, false when it is not a whole number
     */
    private static function wholeNumber($value)
    {
        if (! is_scalar($value) && $value !== null) {
            return false;
        }

        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        // "6 000", "6.000" and "6,000" are how people write six thousand. A
        // separator anywhere else ("6000.5", "6,5") is a fraction, not that.
        if (preg_match('/^\d{1,3}(?:[ .,\x{00A0}\x{202F}]\d{3})+$/u', $value)) {
            $value = preg_replace('/\D/u', '', $value);
        }

        if (! ctype_digit($value) || strlen($value) > 9) {
            return false;
        }

        return (int) $value === 0 ? null : (int) $value;
    }
}
