<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * jQuery, moment, the icon fonts and Bootstrap 4 are gone. What was written
 * for them does not fail, it silently does nothing: a menu that stays shut, a
 * label that shows although only a screen reader should say it.
 */
class FrontEndTest extends TestCase
{
    private const GONE = [
        'data-toggle, data-dismiss or data-target: Bootstrap 5 has data-bs-…' => '/\bdata-(?:toggle|dismiss|target|parent|ride)=/',
        'sr-only: it is visually-hidden' => '/\bsr-only\b/',
        'form-group, form-row, input-group: a field stands in .field' => '/\b(?:form-group|form-row|input-group)\b/',
        'btn-block, dropdown-menu-right, text-muted, badge-pill: gone in Bootstrap 5' => '/\b(?:btn-block|dropdown-menu-right|text-muted|badge-pill)\b/',
        'js-date-picker: DayType brings its own calendar' => '/\bjs-date-picker\b/',
        'an icon font: common/_icon.html.twig draws the icons' => '/class="[^"]*\b(?:fa[bsr]?|mdi) (?:fa|mdi)-/',
        'jQuery' => '/(?<![\w$])(?:\$\(|jQuery\b)|\bfrom \'(?:jquery|moment)\'/',
    ];

    public function testNothingIsWrittenForWhatIsGone(): void
    {
        $project = dirname(__DIR__, 2);
        $found = [];
        $checked = 0;
        foreach ((new Finder())->files()->in([$project.'/templates', $project.'/assets/js', $project.'/src/Form'])->name(['*.twig', '*.js', '*.php']) as $file) {
            ++$checked;
            foreach (self::GONE as $what => $pattern) {
                if (preg_match($pattern, $file->getContents(), $match)) {
                    $found[] = $file->getRelativePathname().': '.$match[0].' ('.$what.')';
                }
            }
        }

        self::assertGreaterThan(90, $checked);
        self::assertSame([], $found);
    }

    public function testEveryScriptAPageAsksForIsBuilt(): void
    {
        $project = dirname(__DIR__, 2);
        preg_match_all("/^\s*\.addEntry\('([^']+)', '\.\/([^']+)'\)/m", (string) file_get_contents($project.'/webpack.config.js'), $entries);
        $built = array_combine($entries[1], $entries[2]);
        foreach ($built as $script) {
            self::assertFileExists($project.'/'.$script);
        }

        $asked = [];
        foreach ((new Finder())->files()->in($project.'/templates')->name('*.twig') as $file) {
            preg_match_all("/encore_entry_script_tags\('([^']+)'\)/", $file->getContents(), $matches);
            $asked = [...$asked, ...$matches[1]];
        }
        self::assertEqualsCanonicalizing(array_keys($built), array_values(array_unique($asked)));
    }
}
