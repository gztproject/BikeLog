<?php

namespace App\Tests\Unit;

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

    public function testFormsAndTheCalendarUseTheSameFormat(): void
    {
        $project = dirname(__DIR__, 2);
        $calendar = (string) file_get_contents($project.'/assets/js/common/dateTimePickerOptions.js');
        $field = (string) file_get_contents($project.'/src/Form/Type/DateTimePickerType.php');

        self::assertStringContainsString("const DATE_FORMAT = 'D. M. YYYY';", $calendar);
        self::assertStringContainsString("public const FORMAT = 'd. M. yyyy';", $field);

        $own = [];
        foreach ((new Finder())->files()->in([$project.'/src/Form', $project.'/assets/js'])->name(['*.php', '*.js']) as $file) {
            if (preg_match('/[\'"]format[\'"]?\s*(?:=>|:)\s*[\'"][^\'"]*[dDmM][^\'"]*[\'"]/', $file->getContents(), $match)) {
                $own[] = $file->getRelativePathname().': '.$match[0];
            }
            if (preg_match('/format:\s*[\'"](?!YYYY[\'"])[^\'"]+[\'"]/', $file->getContents(), $match)) {
                $own[] = $file->getRelativePathname().': '.$match[0];
            }
        }
        self::assertSame([], $own, 'A date field takes its format from DateTimePickerType::FORMAT, a calendar from DATE_FORMAT.');
    }
}
