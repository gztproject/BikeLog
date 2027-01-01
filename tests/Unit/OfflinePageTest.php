<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The page a phone shows without a connection is kept on the phone, apart from everything else.
 */
final class OfflinePageTest extends TestCase
{
    public function testAPhoneFetchesThePageAgainWhenItChanges(): void
    {
        $version = substr(hash('sha256', $this->file('public/offline.html')), 0, 12);

        self::assertStringContainsString("const VERSION = '$version';", $this->file('public/sw.js'), 'Put this into public/sw.js, or phones keep the old page.');
    }

    public function testThePageNeedsNothingFromTheServer(): void
    {
        self::assertDoesNotMatchRegularExpression('/\b(?:src|href)=|url\(|@import/', $this->file('public/offline.html'));
    }

    public function testItHasTheColoursOfTheApp(): void
    {
        $tokens = $this->file('assets/scss/_tokens.scss');
        [$light, $dark] = explode(":root[data-theme='dark']", $tokens);
        $page = $this->file('public/offline.html');
        $base = $this->file('templates/base.html.twig');

        foreach (['light' => $light, 'dark' => $dark] as $theme => $colours) {
            foreach (['ground' => 'ground', 'text' => 'text', 'soft' => 'soft', 'on-strong' => 'on-strong'] as $name => $token) {
                self::assertSame(1, preg_match("/--theme-$token: (#[0-9a-f]{6});/", $colours, $match));
                $rule = 'light' === $theme ? ':root {' : ":root[data-theme='dark'] {";
                self::assertMatchesRegularExpression('/'.preg_quote($rule, '/').'[^}]*--'.$name.': '.$match[1].';/', $page, "$theme $name");
                if ('ground' === $name) {
                    self::assertStringContainsString("data-$theme=\"$match[1]\"", $base);
                }
            }
        }
    }

    private function file(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2).'/'.$path);
    }
}
