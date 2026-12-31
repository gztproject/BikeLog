<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The app keeps cars as well as motorcycles, and calls the same thing by the
 * same word on every page and in every email.
 */
final class WordingTest extends TestCase
{
    /**
     * @dataProvider unwantedWords
     */
    public function testAWordThatWasReplacedDoesNotComeBack(string $locale, string $pattern, string $instead): void
    {
        $found = [];
        foreach (['messages', 'validators'] as $domain) {
            foreach ($this->texts(Yaml::parseFile(dirname(__DIR__, 2)."/translations/$domain.$locale.yaml")) as $key => $text) {
                if ('label.kind.motorcycle' !== $key && preg_match($pattern, $text)) {
                    $found[] = "$domain.$key: $text";
                }
            }
        }

        self::assertSame([], $found, "Say \"$instead\".");
    }

    public static function unwantedWords(): iterable
    {
        yield 'English, vehicle' => ['en', '/\b(bikes?|motorcycles?)\b/i', 'vehicle'];
        yield 'English, refuelling' => ['en', '/refueling/i', 'refuelling'];
        yield 'Slovenian, vozilo' => ['sl', '/\bmotor(j\w*|ja)?\b/iu', 'vozilo'];
        yield 'Slovenian, točenje' => ['sl', '/polnjenj/iu', 'točenje'];
        yield 'Slovenian, servis' => ['sl', '/vzdrževanj/iu', 'servis'];
    }

    /**
     * @return iterable<string, string>
     */
    private function texts(array $messages, string $prefix = ''): iterable
    {
        foreach ($messages as $key => $message) {
            if (is_array($message)) {
                yield from $this->texts($message, $prefix.$key.'.');
            } else {
                yield $prefix.$key => (string) $message;
            }
        }
    }
}
