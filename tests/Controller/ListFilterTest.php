<?php

namespace App\Tests\Controller;

use App\Tests\Support\CatalogueWebTestCase;

/**
 * On a phone everything stands in one column, so what narrows a list has to
 * come before the list, not after its last row.
 */
final class ListFilterTest extends CatalogueWebTestCase
{
    /**
     * @dataProvider lists
     */
    public function testTheFilterStandsAboveTheList(string $url): void
    {
        $this->addBike('rider', null);
        $page = $this->browserInEnglish('rider')->request('GET', $url);
        self::assertResponseIsSuccessful();

        self::assertCount(1, $page->filter('.filter-panel'));
        self::assertCount(1, $page->filter('.filter-panel + .inventory-panel table'));
        self::assertSame(
            ['Vehicle', 'Year', 'From', 'To'],
            $page->filter('.filter-panel label')->each(static fn ($label): string => trim($label->text()))
        );
        foreach ($page->filter('.filter-panel label') as $label) {
            self::assertCount(1, $page->filter('#'.$label->getAttribute('for')), 'every label belongs to a field');
        }
    }

    public static function lists(): iterable
    {
        yield 'refuellings' => ['/dashboard/refueling'];
        yield 'maintenance' => ['/dashboard/maintenance'];
    }
}
