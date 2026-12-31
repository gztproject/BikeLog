<?php

namespace App\Tests\Controller\Due;

use App\Tests\Support\CatalogueWebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * What is due: one row for each vehicle on Home, and the whole list on the
 * page of a vehicle, tasks of the service plan and reminders together.
 */
class DuePagesTest extends CatalogueWebTestCase
{
    public function testHomeHasARowForEveryVehicleWithWhatIsMostUrgent(): void
    {
        [$bike, $car] = $this->garage();
        $this->addBike('rider', null, 'Vespa');
        $rider = $this->browser('rider');

        $page = $rider->request('GET', '/dashboard?_locale=en');
        self::assertResponseIsSuccessful();
        self::assertSame("What's due", $page->filter('h1')->text());
        // The vehicle that needs something soonest is on top, the one with nothing to follow at the end.
        self::assertSame(['Tracer', 'Family car', 'Vespa'], $page->filter('.book h2')->each(static fn (Crawler $name): string => $name->text()));

        [$tracer, $family, $vespa] = $page->filter('.book')->each(static fn (Crawler $row): Crawler => $row);
        self::assertSame('Lubricate chain | overdue by 1,200 km', $this->lines($tracer)[0]);
        self::assertSame('Replace engine oil | 6,000 km left', $this->lines($tracer)[1]);
        self::assertSame(['Vignette | overdue by 3 days', 'Registration | 12 days left, Due soon', 'Insurance | 120 days left'], $this->lines($family));
        self::assertStringContainsString('Nothing to follow yet', $vespa->text());

        // What needs doing leads to where it is written down; what is not due yet leads nowhere.
        self::assertSame(
            ['/dashboard/reminder/'.$this->reminderId($car, 'Vignette').'/done', '/dashboard/reminder/'.$this->reminderId($car, 'Registration').'/done'],
            $family->filter('.book__what a')->each(static fn (Crawler $link): string => (string) $link->attr('href'))
        );
        self::assertStringStartsWith('/dashboard/maintenance/new/'.$bike->getId().'?task=', $tracer->filter('.book__what a')->attr('href'));
        foreach (['.book__open' => '/dashboard/bike/', '.book__refuel' => '/dashboard/refueling/new/', '.book__service' => '/dashboard/maintenance/new/'] as $link => $url) {
            self::assertSame($url.$bike->getId(), $tracer->filter($link)->attr('href'));
        }

        // Somebody else sees none of it.
        $other = $this->browser('other-rider')->request('GET', '/dashboard?_locale=en');
        self::assertCount(0, $other->filter('.book'));
        self::assertStringContainsString('You have no vehicles yet.', $other->filter('main')->text());
        self::assertCount(1, $other->filter('main a[href="/dashboard/bike/new"]'));
    }

    public function testHomeSaysAboutWhenADistanceWillBeReached(): void
    {
        $this->garage();
        $when = $this->browser('rider')->request('GET', '/dashboard?_locale=en')->filter('.book')->first()->filter('.book__when');

        // 2,000 km in the two months since it was bought: 6,000 km are about half a year away.
        self::assertSame(1, preg_match('/^around (\d{1,2}\. \d{1,2}\. \d{4})$/', $when->eq(1)->text(), $shown), $when->eq(1)->text());
        $expected = \DateTimeImmutable::createFromFormat('!j. n. Y', $shown[1]);
        self::assertInstanceOf(\DateTimeImmutable::class, $expected);
        self::assertGreaterThan(new \DateTimeImmutable('today +150 days'), $expected);
        self::assertLessThan(new \DateTimeImmutable('today +200 days'), $expected);
        // What is behind already has no such day.
        self::assertSame('at 10,800 km', $when->eq(0)->text());
    }

    public function testHomeSpeaksSlovenian(): void
    {
        $this->garage();
        $rider = $this->browser('rider');

        $page = $rider->request('GET', '/dashboard?_locale=sl');
        self::assertSame('Kaj je na vrsti', $page->filter('h1')->text());
        $text = $page->filter('main')->text();
        foreach (['Mazanje verige', '1,200 km čez rok', '3 dni čez rok', 'še 12 dni', 'še 120 dni', 'Natoči', 'Zadnji vnosi'] as $expected) {
            self::assertStringContainsString($expected, $text);
        }
        foreach (['label.', 'title.', 'body.', 'action.', 'status.', 'menu.'] as $leftover) {
            self::assertStringNotContainsString($leftover, $text);
        }
        self::assertStringContainsString('Opomniki', $page->filter('nav')->text());
    }

    /**
     * @dataProvider daysInSlovenian
     */
    public function testTheSignCountsDaysTheSlovenianWay(int $days, string $expected): void
    {
        $this->addReminder($this->addBike('rider', null, 'Vespa'), 'Zavarovanje', sprintf('today %+d days', $days));
        $sign = $this->browser('rider')->request('GET', '/dashboard?_locale=sl')->filter('.book .status-pill');
        self::assertStringStartsWith($expected, $sign->text());
    }

    /**
     * @return array<string, array{int, string}>
     */
    public static function daysInSlovenian(): array
    {
        return [
            'one left' => [1, 'še 1 dan'],
            'two left' => [2, 'še 2 dneva'],
            'three left' => [3, 'še 3 dni'],
            'five left' => [5, 'še 5 dni'],
            'today' => [0, 'danes'],
            'one over' => [-1, '1 dan čez rok'],
            'two over' => [-2, '2 dneva čez rok'],
            'five over' => [-5, '5 dni čez rok'],
        ];
    }

    public function testARowStaysShortButNeverHidesAReminderThatIsDue(): void
    {
        $model = $this->addModel('Tracer');
        foreach (range(1, 8) as $number) {
            $this->addModelLine($model, $this->addTask('Task '.$number), 100 * $number);
        }
        $bike = $this->addBike('rider', $model, 'Tracer');
        $this->addService($bike, 'today -20 days', 12000, []);       // 2,000 km on: all eight are overdue
        $this->addReminder($bike, 'Registration', 'today -1 day');

        $row = $this->browser('rider')->request('GET', '/dashboard?_locale=en')->filter('.book');
        $items = $row->filter('.book__item');
        self::assertCount(3, $items);
        $onPhone = $row->filter('.book__item:not(.book__item--wide) .book__what')->each(static fn (Crawler $title): string => $title->text());
        self::assertCount(2, $onPhone);
        self::assertContains('Registration', $onPhone);
        self::assertSame('+7 more', $row->filter('.book__more--phone')->text());
        self::assertSame('+6 more', $row->filter('.book__more--wide')->text());
    }

    public function testTheVehiclePageListsServiceTasksAndRemindersTogether(): void
    {
        [$bike, $car] = $this->garage();
        $this->addReminder($bike, 'Technical inspection', 'today +5 days', null, 12);
        $rider = $this->browser('rider');

        $crawler = $rider->request('GET', '/dashboard/bike/'.$bike->getId().'?_locale=en');
        self::assertResponseIsSuccessful();
        $rows = $crawler->filter('.due-row');
        self::assertSame(['Lubricate chain', 'Technical inspection', 'Replace engine oil'], $rows->filter('.due-row__what')->each(static fn (Crawler $title): string => $title->text()));
        self::assertSame(['overdue by 1,200 km', '5 days left, Due soon', '6,000 km left'], $rows->filter('.status-pill')->each(static fn (Crawler $sign): string => $sign->text()));
        self::assertSame(['Log the service', 'Done'], $rows->filter('a.btn')->each(static fn (Crawler $link): string => $link->text()), 'nothing to do about the oil yet');
        self::assertSame((new \DateTimeImmutable('today +5 days'))->format('j. n. Y'), $rows->eq(1)->filter('.due-row__when')->text());
        self::assertMatchesRegularExpression('/^at 18,000 km \(around \d{1,2}\. \d{1,2}\. \d{4}\)$/', $rows->eq(2)->filter('.due-row__when')->text());

        self::assertCount(1, $crawler->filter('a[href="/dashboard/reminder?bike='.$bike->getId().'"]'));
        self::assertCount(1, $crawler->filter('a[href="/dashboard/reminder/new?bike='.$bike->getId().'"]'));

        // A car without a plan still has its reminders.
        $crawler = $rider->request('GET', '/dashboard/bike/'.$car->getId());
        self::assertSame(['Vignette', 'Registration', 'Insurance'], $crawler->filter('.due-row__what')->each(static fn (Crawler $title): string => $title->text()));
    }

    public function testLogTheServiceOpensTheFormWithThatTask(): void
    {
        [$bike] = $this->garage();
        $rider = $this->browser('rider');

        $home = $rider->request('GET', '/dashboard?_locale=en');
        $page = $rider->request('GET', '/dashboard/bike/'.$bike->getId());
        foreach ([$home->filter('.book__what')->selectLink('Lubricate chain'), $page->selectLink('Log the service')] as $link) {
            $form = $rider->click($link->link());
            self::assertResponseIsSuccessful();
            $done = $form->filter('input[data-job][checked]');
            self::assertCount(1, $done);
            self::assertStringContainsString('Lubricate chain', $done->closest('.job')->text());
        }

        // Anything else in that place is ignored.
        foreach (['nonsense', '00000000-0000-0000-0000-000000000000'] as $task) {
            $form = $rider->request('GET', '/dashboard/maintenance/new/'.$bike->getId().'?task='.$task);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $form->filter('input[data-job][checked]'));
            self::assertCount(2, $form->filter('input[data-job]'), 'what the plan has is there to tick');
        }
    }

    /**
     * A motorcycle with a plan (chain overdue, oil far away) and a car without
     * one, with three reminders: one overdue, one due soon, one far away.
     *
     * @return array{\App\Entity\Bike\Bike, \App\Entity\Bike\Bike}
     */
    private function garage(): array
    {
        $chain = $this->addTask('Lubricate chain', $this->addComponent('Chain'), ['sl' => 'Mazanje verige']);
        $oil = $this->addTask('Replace engine oil', $this->addComponent('Engine'));
        $model = $this->addModel('Tracer');
        $this->addModelLine($model, $chain, 800);
        $this->addModelLine($model, $oil, 6000);
        $bike = $this->addBike('rider', $model, 'Tracer');
        $this->addService($bike, 'today -20 days', 12000, [$oil]);      // bought at 10,000 km two months ago

        $car = $this->addBike('rider', null, 'Family car');
        $this->addReminder($car, 'Insurance', 'today +120 days', null, 12);
        $this->addReminder($car, 'Vignette', 'today -3 days', null, 12);
        $this->addReminder($car, 'Registration', 'today +12 days', null, 12);

        return [$bike, $car];
    }

    private function reminderId(object $bike, string $title): string
    {
        foreach ($this->reload(\App\Entity\Bike\Bike::class, $bike)->getReminders() as $reminder) {
            if ($reminder->getTitle() === $title) {
                return (string) $reminder->getId();
            }
        }

        self::fail('No reminder called '.$title.'.');
    }

    /**
     * @return string[] each item of a row: what it is, and what its sign says
     */
    private function lines(Crawler $row): array
    {
        return $row->filter('.book__item')->each(static fn (Crawler $item): string => $item->filter('.book__what')->text().' | '.$item->filter('.status-pill')->text());
    }
}
