<?php

namespace App\Tests\Unit;

use App\Form\DataTransformer\DayTransformer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Yaml;

/**
 * Every date is shown the Slovenian way, 31. 12. 2026, in both languages:
 * the format is set once, and no page or email chooses its own.
 */
class DateFormatTest extends TestCase
{
    public function testTheFormatIsSetOnceForEveryPageAndEmail(): void
    {
        $twig = Yaml::parseFile(dirname(__DIR__, 2).'/config/packages/twig.yaml');

        self::assertSame('j. n. Y', $twig['twig']['date']['format'] ?? null);
        self::assertSame('31. 12. 2026', (new \DateTimeImmutable('2026-12-31'))->format($twig['twig']['date']['format']));
        self::assertSame('5. 1. 2027', (new \DateTimeImmutable('2027-01-05'))->format($twig['twig']['date']['format']));
    }

    public function testNoPageOrEmailChoosesItsOwnFormat(): void
    {
        $own = [];
        $checked = 0;
        foreach ((new Finder())->files()->in(dirname(__DIR__, 2).'/templates')->name('*.twig') as $file) {
            ++$checked;
            // A year on its own, date('Y'), is not a date.
            preg_match_all('/\|\s*(?:date\(\s*[\'"](?!Y[\'"])[^\'"]*[\'"]|format_date\b|format_datetime\b)[^}%]*/', $file->getContents(), $matches);
            foreach ($matches[0] as $match) {
                $own[] = $file->getRelativePathname().': '.trim($match);
            }
        }

        self::assertGreaterThan(50, $checked);
        self::assertSame([], $own, 'Write {{ day|date }} and leave the format out.');
    }

    /**
     * tests/js/common/days.test.cjs holds the calendar to the same format.
     */
    public function testEveryDateInAFormIsADayField(): void
    {
        self::assertSame('j. n. Y', DayTransformer::FORMAT);

        $own = [];
        $checked = 0;
        foreach ((new Finder())->files()->in(dirname(__DIR__, 2).'/src/Form')->notPath('Type/DayType.php')->name('*.php') as $file) {
            ++$checked;
            if (preg_match('/\\b(?:DateType|DateTimeType|BirthdayType)::class|[\'"]format[\'"]\s*=>/', $file->getContents(), $match)) {
                $own[] = $file->getRelativePathname().': '.$match[0];
            }
        }
        self::assertGreaterThan(5, $checked);
        self::assertSame([], $own, 'Use DayType, which knows how a date is written and brings the calendar.');
    }
}
