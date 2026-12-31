<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Yaml;

/**
 * A text that a page refers to has to exist in both languages. One that is
 * missing shows as its key, "label.workshop", or in the other language.
 */
class TranslationKeysTest extends TestCase
{
    private const LANGUAGES = ['en', 'sl'];

    public function testBothLanguagesHaveTheSameTexts(): void
    {
        foreach (['messages', 'validators'] as $domain) {
            $english = array_keys($this->texts($domain, 'en'));
            $slovenian = array_keys($this->texts($domain, 'sl'));

            self::assertSame([], array_values(array_diff($english, $slovenian)), $domain.': in English only.');
            self::assertSame([], array_values(array_diff($slovenian, $english)), $domain.': in Slovenian only.');
        }
    }

    public function testNoTextIsEmpty(): void
    {
        foreach (self::LANGUAGES as $language) {
            foreach ($this->texts('messages', $language) as $key => $text) {
                self::assertNotSame('', trim((string) $text), $language.': '.$key.' is empty.');
            }
        }
    }

    public function testEveryTextThatAPageRefersToExists(): void
    {
        $texts = $this->texts('messages', 'en');
        $groups = array_unique(array_map(static fn (string $key): string => explode('.', $key)[0], array_keys($texts)));
        $project = dirname(__DIR__, 2);

        $files = (new Finder())->files()
            ->in([$project.'/templates', $project.'/src', $project.'/assets/js'])
            ->name(['*.twig', '*.php', '*.js'])
            ->notPath('Migrations');

        $missing = [];
        $found = 0;
        foreach ($files as $file) {
            // A quoted word.word[.word]: how every text is referred to, in Twig, PHP and JavaScript alike.
            preg_match_all('/[\'"]([a-z][A-Za-z0-9_]*(?:\.[A-Za-z0-9_]+)+)[\'"]/', $file->getContents(), $matches);
            foreach (array_unique($matches[1]) as $key) {
                if (! in_array(explode('.', $key)[0], $groups, true)) {
                    continue;
                }
                ++$found;
                // "label.kind" on its way to becoming "label.kind.car" is a group, not a text.
                if (! isset($texts[$key]) && ! $this->isGroup($key, $texts)) {
                    $missing[] = $key.' ('.$file->getRelativePathname().')';
                }
            }
        }

        self::assertGreaterThan(400, $found, 'The search no longer finds the texts that pages refer to.');
        self::assertSame([], $missing, 'Referred to, but not in translations/messages.en.yaml.');
    }

    /**
     * @param array<string, mixed> $texts
     */
    private function isGroup(string $key, array $texts): bool
    {
        foreach ($texts as $existing => $text) {
            if (str_starts_with($existing, $key.'.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed> every text of a language, by its dotted key
     */
    private function texts(string $domain, string $language): array
    {
        $flat = [];
        $walk = static function (array $node, string $prefix) use (&$walk, &$flat): void {
            foreach ($node as $key => $value) {
                $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
                if (is_array($value)) {
                    $walk($value, $path);
                } else {
                    $flat[$path] = $value;
                }
            }
        };
        $walk(Yaml::parseFile(dirname(__DIR__, 2).'/translations/'.$domain.'.'.$language.'.yaml') ?? [], '');

        return $flat;
    }
}
