<?php

namespace App\Tests\Controller;

use App\Tests\Support\CatalogueWebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * On a phone everything stands in one column, so what narrows a list has to
 * come before the list, not after its last row. A tab for each vehicle, and a
 * period that stays folded until it is used.
 */
final class ListFilterTest extends CatalogueWebTestCase
{
    /**
     * @dataProvider lists
     */
    public function testTheFilterStandsAboveTheList(string $url): void
    {
        $bike = $this->addBike('rider', null);
        $this->addRefueling($bike, '-5 days', 20000);
        $this->addService($bike, '-4 days', 20010, [$this->addTask('Oil change')]);
        $page = $this->browserInEnglish('rider')->request('GET', $url);
        self::assertResponseIsSuccessful();

        self::assertCount(1, $page->filter('details.filter-panel:not([open])'));
        self::assertCount(1, $page->filter('.filter-panel ~ * table'));
        self::assertSame(
            ['Year', 'From', 'To'],
            $page->filter('.filter-panel label')->each(static fn (Crawler $label): string => trim($label->text()))
        );
        foreach ($page->filter('.filter-panel label') as $label) {
            self::assertCount(1, $page->filter('#'.$label->getAttribute('for')), 'every label belongs to a field');
        }
        self::assertCount(0, $page->filter('.vehicle-tabs'), 'with one vehicle there is nothing to choose');
    }

    /**
     * @dataProvider lists
     */
    public function testEachVehicleHasATabInItsOwnColourAndTheDatesStay(string $url): void
    {
        $tracer = $this->addBike('rider', null, 'Tracer');
        $berlingo = $this->addBike('rider', null, 'Berlingo');
        $this->addBike('other-rider', null, 'Vespa');
        $client = $this->browserInEnglish('rider');

        $tabs = $client->request('GET', $url)->filter('.vehicle-tabs__tab');
        self::assertSame(['All', 'Tracer', 'Berlingo'], $tabs->each(static fn (Crawler $tab): string => trim($tab->text())));
        self::assertSame([null, '1', '2'], $tabs->each(static fn (Crawler $tab): ?string => $tab->attr('data-vehicle')));
        self::assertSame(['true', null, null], $tabs->each(static fn (Crawler $tab): ?string => $tab->attr('aria-current')));

        $page = $client->request('GET', $url.'?dateFrom=1735686000&year=2025&page=3&bike='.$berlingo->getId());
        $tabs = $page->filter('.vehicle-tabs__tab');
        self::assertSame([null, null, 'true'], $tabs->each(static fn (Crawler $tab): ?string => $tab->attr('aria-current')));
        parse_str((string) parse_url((string) $tabs->eq(1)->attr('href'), PHP_URL_QUERY), $query);
        ksort($query);
        self::assertSame(['bike' => (string) $tracer->getId(), 'dateFrom' => '1735686000', 'year' => '2025'], $query, 'the page starts over');
        self::assertCount(1, $page->filter('details.filter-panel[open]'), 'dates in use are not hidden');
    }

    public static function lists(): iterable
    {
        yield 'refuellings' => ['/dashboard/refueling'];
        yield 'maintenance' => ['/dashboard/maintenance'];
    }
}
