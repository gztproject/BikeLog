<?php

namespace App\Tests\Unit;

use App\Twig\MoneyExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Every cost and price is shown the same way, euros with cents and the sign
 * behind the amount: 1,234.50 €. The format is set once, and no page, email
 * or script chooses its own.
 */
class MoneyFormatTest extends TestCase
{
    /**
     * The same amounts as in tests/js/common/money.test.cjs.
     *
     * @dataProvider amounts
     */
    public function testAnAmountIsEurosWithCents(float|int|string|null $amount, string $shown): void
    {
        self::assertSame($shown, (new MoneyExtension())->euros($amount));
    }

    public function amounts(): array
    {
        return [
            'nothing recorded' => [null, "0.00\u{00A0}€"],
            'nothing' => [0, "0.00\u{00A0}€"],
            'whole euros' => [15, "15.00\u{00A0}€"],
            'cents' => [14.5, "14.50\u{00A0}€"],
            'as the database gives it' => ['28.00', "28.00\u{00A0}€"],
            'thousands' => [1234.5, "1,234.50\u{00A0}€"],
            'millions' => [1234567.891, "1,234,567.89\u{00A0}€"],
        ];
    }

    public function testAPricePerLitreHasThreeDecimals(): void
    {
        self::assertSame("1.470\u{00A0}€", (new MoneyExtension())->eurosPerLitre(18.23 / 12.4));
    }

    public function testNoPageOrEmailWritesItsOwnAmounts(): void
    {
        $own = [];
        $checked = 0;
        $used = 0;
        foreach ((new Finder())->files()->in(dirname(__DIR__, 2).'/templates')->name('*.twig') as $file) {
            ++$checked;
            foreach (explode("\n", $file->getContents()) as $number => $line) {
                $used += preg_match_all('/\|\s*(?:mail_)?euros\b/', $line);
                // The unit behind a field that is typed in is not an amount.
                $line = str_replace(['<span class="input-group-text">€</span>', "figure(form.price, '€', null)"], '', $line);
                if (preg_match('/€|&euro;|\bEUR\b|format_currency|(?:cost|costs|price|spend)\s*\|\s*(?:number_format|format_number|round)/i', $line)) {
                    $own[] = $file->getRelativePathname().':'.($number + 1).': '.trim($line);
                }
            }
        }

        self::assertGreaterThan(50, $checked);
        self::assertGreaterThan(20, $used);
        self::assertSame([], $own, 'Write {{ cost|euros }} on a page and {{ cost|mail_euros }} in an email.');
    }

    public function testNoScriptWritesItsOwnAmounts(): void
    {
        $own = [];
        foreach ((new Finder())->files()->in(dirname(__DIR__, 2).'/assets/js')->name('*.js')->notPath('common/money.js') as $file) {
            $source = str_replace('<span class="input-group-text">€</span>', '', $file->getContents());
            if (preg_match('/.*(?:€|\bEUR\b|(?:cost|price)\w*\.toFixed).*/i', $source, $match)) {
                $own[] = $file->getRelativePathname().': '.trim($match[0]);
            }
        }

        self::assertSame([], $own, 'Use formatEuros from common/money.js.');
    }

    public function testEveryMoneyFieldShowsCents(): void
    {
        $without = [];
        $fields = 0;
        foreach ((new Finder())->files()->in(dirname(__DIR__, 2).'/src/Form')->name('*.php') as $file) {
            preg_match_all('/\'(cost|price|purchasePrice|unspecifiedCosts)\',\s*\w+::class,\s*\[(.*?)\'attr\'/s', $file->getContents(), $matches, PREG_SET_ORDER);
            foreach ($matches as [, $field, $options]) {
                ++$fields;
                if (! preg_match('/\'scale\'\s*=>\s*2\b/', $options)) {
                    $without[] = $file->getRelativePathname().': '.$field;
                }
            }
        }

        self::assertSame(5, $fields);
        self::assertSame([], $without, 'A money field needs scale => 2.');
    }
}
