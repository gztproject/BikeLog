<?php

namespace App\Form\DataTransformer;

use Symfony\Component\Form\DataTransformerInterface;
use Symfony\Component\Form\Exception\TransformationFailedException;

/**
 * Writes a day as 31. 12. 2026 and reads it the way people type it: with or
 * without the spaces, with leading zeros, and with the year in two digits.
 * The calendar in the browser reads the same (assets/js/common/days.js).
 *
 * @implements DataTransformerInterface<\DateTimeInterface, string>
 */
final class DayTransformer implements DataTransformerInterface
{
    public const FORMAT = 'j. n. Y';

    /** How many years ahead 1. 5. 35 can still be 2035. Beyond that it is in the past century. */
    private const YEARS_AHEAD = 10;

    public function transform(mixed $value): string
    {
        return $value instanceof \DateTimeInterface ? $value->format(self::FORMAT) : '';
    }

    public function reverseTransform(mixed $value): ?\DateTime
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $value));
        if ($text === '') {
            return null;
        }
        if (! preg_match('/^(\d{1,2})\. ?(\d{1,2})\. ?(\d{4}|\d{2})\.?$/', $text, $part)) {
            throw new TransformationFailedException('This is not a day.');
        }

        [, $day, $month, $year] = array_map('intval', $part);
        if (strlen($part[3]) === 2) {
            $year += 2000;
            $year -= $year > (int) date('Y') + self::YEARS_AHEAD ? 100 : 0;
        }
        if (! checkdate($month, $day, $year)) {
            throw new TransformationFailedException('There is no such day.');
        }

        return new \DateTime(sprintf('%04d-%02d-%02d 00:00:00', $year, $month, $day));
    }
}
