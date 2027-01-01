<?php

namespace App\Tests\Unit;

use App\PumpStop\PumpShares;
use PHPUnit\Framework\TestCase;

/**
 * What each vehicle gets when several are filled one after another.
 * tests/js/refueling/figures.test.cjs holds the script against the same
 * examples.
 */
final class PumpSharesTest extends TestCase
{
    /**
     * @dataProvider examples
     */
    public function testEachGetsItsPartAndTogetherTheyComeToTheWhole(array $example): void
    {
        $shares = PumpShares::of($example['readings'], $example['paid'], $example['paid']);

        self::assertEqualsWithDelta($example['litres'], array_column($shares, 'litres'), 0.000001);
        self::assertEqualsWithDelta($example['amounts'], array_column($shares, 'paid'), 0.000001);
        self::assertSame(array_column($shares, 'paid'), array_column($shares, 'euros'));
        if ($example['paid'] !== null) {
            self::assertEqualsWithDelta($example['paid'], array_sum(array_column($shares, 'paid')), 0.000001);
        }
    }

    public function examples(): iterable
    {
        foreach (json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/pump-shares.json'), true, 512, JSON_THROW_ON_ERROR) as $example) {
            yield $example['name'] => [$example];
        }
    }
}
