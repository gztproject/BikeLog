<?php

namespace App\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * {{ day|month_name }}: the heading of a month in a list, December 2026, in
 * the language of the page. A single day is always {{ day|date }}.
 */
final class MonthExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [new TwigFilter('month_name', [$this, 'monthName'])];
    }

    public function monthName(\DateTimeInterface $day): string
    {
        $formatter = new \IntlDateFormatter(\Locale::getDefault(), \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $day->getTimezone(), null, 'LLLL y');
        $name = (string) $formatter->format($day);

        return mb_strtoupper(mb_substr($name, 0, 1)).mb_substr($name, 1);
    }
}
