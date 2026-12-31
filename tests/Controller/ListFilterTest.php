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

    /**
     * @dataProvider lists
     */
    public function testAYearCanBeChosenFromTheOldestEntryOn(string $url): void
    {
        $task = $this->addTask('Oil change');
        $thisYear = (int) date('Y');
        foreach (['rider' => $thisYear - 2, 'other-rider' => $thisYear - 9] as $owner => $year) {
            $bike = $this->addBike($owner, null);
            $this->addRefueling($bike, $year.'-07-01', 20000);
            $this->addService($bike, $year.'-08-01', 20010, [$task]);
        }
        $years = static fn (Crawler $page): array => $page->filter('#dateFieldYear option')->each(static fn (Crawler $year): string => $year->text());

        self::assertSame(['All years', (string) $thisYear], $years($this->browserInEnglish('admin')->request('GET', $url)), 'nothing recorded yet');

        $rider = $this->browserInEnglish('rider');
        $page = $rider->request('GET', $url.'?year='.($thisYear - 1).'&dateFrom=1735686000');
        self::assertSame(['All years', (string) $thisYear, (string) ($thisYear - 1), (string) ($thisYear - 2)], $years($page), 'what others recorded does not count');
        self::assertSame((string) ($thisYear - 1), $page->filter('#dateFieldYear option[selected]')->attr('value'));
    }

    public function testALongListHasItsPagesUnderneath(): void
    {
        $bike = $this->addBike('rider', null);
        for ($day = 1; $day <= 110; ++$day) {
            $this->addRefueling($bike, 'today -'.(120 - $day).' days', 20000 + $day * 100);
        }
        $rider = $this->browserInEnglish('rider');
        $url = '/dashboard/refueling?bike='.$bike->getId();
        $pages = static fn (Crawler $page): array => $page->filter('.pages > *')->each(static fn (Crawler $link): string => $link->attr('aria-label') ?? $link->text());

        $page = $rider->request('GET', $url);
        self::assertSame(['1', '2', '…', '6', 'Next page'], $pages($page));
        self::assertSame('1', $page->filter('.pages [aria-current="page"]')->text());

        $page = $rider->click($page->selectLink('6')->link());
        self::assertSame(['Previous page', '1', '…', '5', '6'], $pages($page));
        self::assertCount(10, $page->filter('.fuel-log__entry'));

        $page = $rider->click($page->filter('.pages [rel="prev"]')->link());
        self::assertSame(['Previous page', '1', '…', '4', '5', '6', 'Next page'], $pages($page));
        parse_str((string) parse_url($rider->getRequest()->getUri(), PHP_URL_QUERY), $query);
        self::assertSame((string) $bike->getId(), $query['bike'], 'the vehicle stays chosen');
    }

    public static function lists(): iterable
    {
        yield 'refuellings' => ['/dashboard/refueling'];
        yield 'maintenance' => ['/dashboard/maintenance'];
    }
}
