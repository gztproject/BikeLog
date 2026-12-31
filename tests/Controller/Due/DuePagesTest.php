<?php

namespace App\Tests\Controller\Due;

use App\Tests\Support\CatalogueWebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * What is due, on the dashboard and on the page of a vehicle: tasks of the
 * service plan and reminders in one list.
 */
class DuePagesTest extends CatalogueWebTestCase
{
    public function testTheDashboardShowsWhatNeedsAttentionOnEveryVehicle(): void
    {
        [$bike, $car] = $this->garage();
        $rider = $this->browser('rider');

        $panel = $rider->request('GET', '/dashboard?_locale=en')->filter('#dashboard-due');
        self::assertResponseIsSuccessful();
        self::assertSame("What's due", $panel->filter('.inventory-panel__title')->text());
        self::assertSame('3', $panel->filter('.inventory-panel__badge')->text());

        $attention = $panel->filter('.service-event-list')->eq(0)->filter('.due-item');
        self::assertSame(
            [
                'Lubricate chain | Overdue | Tracer | Overdue by 1,200 km (due at 10,800 km)',
                'Vignette | Overdue | Family car | Overdue by 3 days',
                'Registration | Due soon | Family car | Due in 12 days',
            ],
            $attention->each(fn (Crawler $item): string => $this->summary($item))
        );
        // What needs doing can be done from here.
        self::assertSame('/dashboard/reminder/'.$this->reminderId($car, 'Vignette').'/done', $attention->eq(1)->selectLink('Done')->attr('href'));
        self::assertStringStartsWith('/dashboard/maintenance/new/'.$bike->getId().'?task=', $attention->eq(0)->selectLink('Log the service')->attr('href'));

        $comingUp = $panel->filter('.service-event-list')->eq(1)->filter('.due-item');
        self::assertSame('Coming up', $panel->filter('.dashboard-due__subtitle')->text());
        $lines = $comingUp->each(fn (Crawler $item): string => $this->summary($item));
        self::assertCount(2, $lines);
        self::assertSame('Insurance | On schedule | Family car | Due in 120 days', $lines[0]);
        // 2,000 km in the two months since it was bought: 6,000 km are about half a year away.
        self::assertMatchesRegularExpression('/^Replace engine oil \| On schedule \| Tracer \| Due in 6,000 km \(due at 18,000 km\) \| expected around \d{1,2}\. \d{1,2}\. \d{4}$/', $lines[1]);
        self::assertSame(1, preg_match('/(\d{1,2}\. \d{1,2}\. \d{4})$/', $lines[1], $shown));
        $expected = \DateTimeImmutable::createFromFormat('!j. n. Y', $shown[1]);
        self::assertInstanceOf(\DateTimeImmutable::class, $expected);
        self::assertGreaterThan(new \DateTimeImmutable('today +150 days'), $expected);
        self::assertLessThan(new \DateTimeImmutable('today +200 days'), $expected);
        self::assertCount(0, $comingUp->filter('a.btn'), 'nothing to do about those yet');

        // Somebody else sees none of it.
        $other = $this->browser('other-rider');
        $text = $other->request('GET', '/dashboard?_locale=en')->filter('#dashboard-due')->text();
        self::assertStringNotContainsString('Vignette', $text);
        self::assertStringContainsString('Nothing is being followed yet.', $text);
    }

    public function testTheDashboardSpeaksSlovenian(): void
    {
        $this->garage();
        $rider = $this->browser('rider');

        $panel = $rider->request('GET', '/dashboard?_locale=sl')->filter('#dashboard-due');
        self::assertSame('Kaj je na vrsti', $panel->filter('.inventory-panel__title')->text());
        $text = $panel->text();
        self::assertStringContainsString('Mazanje verige', $text, 'the task has a Slovenian name');
        self::assertStringContainsString('Zapadlo', $text);
        self::assertStringContainsString('Kmalu zapade', $text);
        self::assertStringContainsString('Sledi', $text);
        self::assertStringContainsString('Opravljeno', $text);
        self::assertStringContainsString('Vnesi servis', $text);
        foreach (['label.', 'title.', 'body.', 'action.', 'status.'] as $leftover) {
            self::assertStringNotContainsString($leftover, $text);
        }
        self::assertStringContainsString('Opomniki', $rider->getCrawler()->filter('nav')->text());
    }

    public function testTheDashboardSaysSoWhenNothingIsDue(): void
    {
        $car = $this->addBike('rider', null, 'Family car');
        $rider = $this->browser('rider');

        $panel = $rider->request('GET', '/dashboard?_locale=en')->filter('#dashboard-due');
        self::assertStringContainsString('Nothing is being followed yet.', $panel->text());
        self::assertCount(0, $panel->filter('.due-item'));

        $this->addReminder($car, 'Insurance', 'today +120 days');
        $panel = $this->browser('rider')->request('GET', '/dashboard?_locale=en')->filter('#dashboard-due');
        self::assertStringContainsString('Nothing is due. Everything you follow is on schedule.', $panel->text());
        self::assertSame('0', $panel->filter('.inventory-panel__badge')->text());
        self::assertCount(1, $panel->filter('.due-item'), 'it is announced under "coming up"');
    }

    public function testALongListOnTheDashboardFoldsServiceTasksAwayButNoReminder(): void
    {
        $model = $this->addModel('Tracer');
        foreach (range(1, 8) as $number) {
            $this->addModelLine($model, $this->addTask('Task '.$number), 100 * $number);
        }
        $bike = $this->addBike('rider', $model, 'Tracer');
        $this->addService($bike, 'today -20 days', 12000, []);       // 2,000 km on: all eight are overdue
        $this->addReminder($bike, 'Registration', 'today -1 day');
        $rider = $this->browser('rider');

        $panel = $rider->request('GET', '/dashboard?_locale=en')->filter('#dashboard-due');
        self::assertSame('9', $panel->filter('.inventory-panel__badge')->text());
        $inSight = $panel->filter('.service-event-list')->eq(0)->filter('.due-item strong')->each(static fn (Crawler $title): string => trim($title->text()));
        self::assertCount(7, $inSight);
        self::assertContains('Registration', $inSight, 'a reminder is never folded away');
        self::assertSame('Show 2 more', trim($panel->filter('details.dashboard-due__more summary')->text()));
        self::assertCount(2, $panel->filter('details.dashboard-due__more .due-item'));
        self::assertCount(0, $panel->filter('details.dashboard-due__more .due-item--reminder'));
    }

    public function testTheVehiclePageListsServiceTasksAndRemindersTogether(): void
    {
        [$bike, $car] = $this->garage();
        $this->addReminder($bike, 'Technical inspection', 'today +5 days', null, 12);
        $rider = $this->browser('rider');

        $crawler = $rider->request('GET', '/dashboard/bike/'.$bike->getId().'?_locale=en');
        self::assertResponseIsSuccessful();
        $items = $crawler->filter('.due-item')->each(fn (Crawler $item): string => $this->summary($item));
        self::assertContains('Lubricate chain | Overdue | Overdue by 1,200 km (due at 10,800 km)', $items);
        self::assertContains('Technical inspection | Due soon | Due in 5 days', $items);
        self::assertCount(1, preg_grep('/^Replace engine oil \| On schedule \| Due in 6,000 km \(due at 18,000 km\) \| expected around /', $items));
        self::assertNotContains('Vignette | Overdue | Overdue by 3 days', $items, 'that one belongs to the car');
        self::assertLessThan(array_search('Technical inspection | Due soon | Due in 5 days', $items, true), array_search('Lubricate chain | Overdue | Overdue by 1,200 km (due at 10,800 km)', $items, true));

        self::assertCount(1, $crawler->filter('a[href="/dashboard/reminder?bike='.$bike->getId().'"]'));
        self::assertCount(1, $crawler->filter('a[href="/dashboard/reminder/new?bike='.$bike->getId().'"]'));

        // A car without a plan still has its reminders.
        $crawler = $rider->request('GET', '/dashboard/bike/'.$car->getId());
        $items = $crawler->filter('.due-item')->each(fn (Crawler $item): string => $this->summary($item));
        self::assertContains('Vignette | Overdue | Overdue by 3 days', $items);
        self::assertContains('Registration | Due soon | Due in 12 days', $items);
    }

    public function testLogTheServiceOpensTheFormWithThatTask(): void
    {
        [$bike] = $this->garage();
        $rider = $this->browser('rider');

        $crawler = $rider->request('GET', '/dashboard?_locale=en');
        $form = $rider->click($crawler->filter('#dashboard-due .due-item')->eq(0)->selectLink('Log the service')->link());
        self::assertResponseIsSuccessful();
        $chosen = $form->filter('tr.maintenance-task-row td.taskInput select option[selected]');
        self::assertCount(1, $chosen);
        self::assertSame('Lubricate chain', trim($chosen->text()));

        // Anything else in that place is ignored.
        foreach (['nonsense', '00000000-0000-0000-0000-000000000000'] as $task) {
            $form = $rider->request('GET', '/dashboard/maintenance/new/'.$bike->getId().'?task='.$task);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $form->filter('tr.maintenance-task-row'));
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
     * Title, status and what the first line under it says, without the date in brackets.
     */
    private function summary(Crawler $item): string
    {
        $parts = [trim($item->filter('.service-event-list__title-row strong')->text()), trim($item->filter('.status-pill')->text())];
        foreach ($item->filter('.service-event-list__meta')->first()->filter('span') as $span) {
            $parts[] = trim((string) preg_replace('/\s+/', ' ', preg_replace('/\s*\(due on [0-9. ]+\)/', '', $span->textContent)));
        }

        return implode(' | ', $parts);
    }
}
