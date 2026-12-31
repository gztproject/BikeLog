<?php

namespace App\Tests\Controller\Refueling;

use App\Entity\Bike\Bike;
use App\Entity\Refueling\CreateRefuelingCommand;
use App\Tests\Support\CatalogueWebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The list of refuellings: month by month with what the month came to, and
 * each tank compared with what the vehicle uses.
 */
final class RefuelingListTest extends CatalogueWebTestCase
{
    public function testMonthsHaveHeadingsWithWhatTheWholeMonthCameTo(): void
    {
        $bike = $this->addBike('rider', null, 'Tracer');
        $this->addRefueling($bike, '2026-04-30', 20000, 10);
        // More in one month than a page of the list holds.
        for ($day = 1; $day <= 25; ++$day) {
            $this->addRefueling($bike, sprintf('2026-05-%02d', $day), 20000 + $day * 200, 10);
        }
        $client = $this->browserInEnglish('rider');
        $url = '/dashboard/refueling?bike='.$bike->getId();

        $page = $client->request('GET', $url);
        self::assertCount(20, $page->filter('.fuel-log__entry'));
        self::assertSame([['May 2026', "250.00 l, 500.00\u{00A0}€"]], $this->months($page));

        $page = $client->request('GET', $url.'&page=2');
        self::assertCount(6, $page->filter('.fuel-log__entry'));
        self::assertSame([['May 2026', "250.00 l, 500.00\u{00A0}€"], ['April 2026', "10.00 l, 20.00\u{00A0}€"]], $this->months($page));

        // Narrowed to some days, a month counts those days only.
        $page = $client->request('GET', $url.'&dateFrom='.strtotime('2026-05-24').'&dateTo='.strtotime('2026-05-31'));
        self::assertSame([['May 2026', "20.00 l, 40.00\u{00A0}€"]], $this->months($page));

        $client->request('GET', '/dashboard?_locale=sl');
        self::assertSame('Maj 2026', $this->months($client->request('GET', $url))[0][0]);
    }

    public function testMonthsOfAllVehiclesAddUpAndLeaveOutThoseOfOthers(): void
    {
        $this->addRefueling($this->addBike('rider', null, 'Tracer'), '2026-05-02', 20000, 10);
        $this->addRefueling($this->addBike('rider', null, 'Berlingo'), '2026-05-03', 90000, 40);
        $this->addRefueling($this->addBike('other-rider', null, 'Vespa'), '2026-05-04', 5000, 5);

        $page = $this->browserInEnglish('rider')->request('GET', '/dashboard/refueling');
        self::assertSame([['May 2026', "50.00 l, 40.00\u{00A0}€"]], $this->months($page));
        self::assertSame(['Berlingo', 'Tracer'], $page->filter('.fuel-log__vehicle')->each(static fn (Crawler $name): string => $name->text()));
        self::assertSame(['2', '1'], $page->filter('.fuel-log__entry')->each(static fn (Crawler $entry): string => $entry->attr('data-vehicle')));
        self::assertCount(0, $page->filter('.average'), 'an average across vehicles says nothing');
    }

    public function testEachTankIsComparedWithTheAverageOrSaysWhyNot(): void
    {
        $bike = $this->addBike('rider', null, 'Tracer');
        $this->addRefueling($bike, '2026-05-01', 20000, 10);
        $this->addRefueling($bike, '2026-05-05', 20300, 12); // 4.00
        $this->addRefueling($bike, '2026-05-09', 20600, 18); // 6.00
        $this->addRefueling($bike, '2026-05-10', 20620, 1); // 5.00, on one litre
        $this->refuel($bike, '2026-05-12', 20800, 7, false, '<b>Half</b> a tank'); // measured with the next full one

        $page = $this->browserInEnglish('rider')->request('GET', '/dashboard/refueling?bike='.$bike->getId());
        self::assertSame(
            [['–', 'partly filled'], ['5.00', 'too little fuel'], ['6.00', '+1.00'], ['4.00', '−1.00'], ['–', 'measuring starts']],
            $page->filter('.fuel-log__entry')->each(static fn (Crawler $entry): array => [
                trim($entry->filter('.fuel-log__consumption')->text()),
                trim($entry->filter('.fuel-log__difference')->text()),
            ])
        );
        self::assertSame("2.000\u{00A0}€", $page->filter('.fuel-log__per-litre')->last()->text(null, false));
        self::assertStringContainsString('<b>Half</b> a tank', $page->filter('.fuel-log__comment')->first()->text());
        self::assertCount(1, $page->filter('.fuel-log__comment a[href*="mlat=46.05"]'));

        self::assertStringContainsString('5.00', $page->filter('.average__figure')->text());
        self::assertSame('Consumption of the last tanks: 4.00, 6.00', $page->filter('.average__chart')->attr('aria-label'));
        self::assertSame(
            ['average__column average__column--less', 'average__column average__column--more'],
            $page->filter('.average__column')->each(static fn (Crawler $column): string => $column->attr('class'))
        );
    }

    public function testAnEmptyListSaysSo(): void
    {
        $bike = $this->addBike('rider', null, 'Tracer');
        $page = $this->browserInEnglish('rider')->request('GET', '/dashboard/refueling?bike='.$bike->getId());

        self::assertResponseIsSuccessful();
        self::assertSame("Can't find any refuellings.", trim($page->filter('.empty-note')->text()));
        self::assertCount(0, $page->filter('table, .average'));
    }

    private function refuel(Bike $bike, string $date, int $odometer, float $litres, bool $full, string $comment): void
    {
        $bike = $this->entityManager()->find(Bike::class, $bike->getId());
        $command = new CreateRefuelingCommand();
        $command->bike = $bike;
        $command->datetime = new \DateTime($date);
        $command->odometer = $odometer;
        $command->fuelQuantity = $litres;
        $command->price = 12;
        $command->isTankFull = $full;
        $command->isNotBreakingContinuum = true;
        $command->comment = $comment;
        $command->latitude = 46.05;
        $command->longitude = 14.5;
        $this->entityManager()->persist($bike->createRefueling($command, $bike->getOwner()));
        $this->entityManager()->flush();
    }

    /**
     * @return list<array{string, string}>
     */
    private function months(Crawler $page): array
    {
        return $page->filter('.fuel-log__month')->each(static fn (Crawler $month): array => [
            trim($month->filter('span')->first()->text()),
            trim($month->filter('span')->last()->text(null, false)),
        ]);
    }
}
