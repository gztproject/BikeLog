<?php

namespace App\Tests\Controller\Reminder;

use App\Entity\Bike\Bike;
use App\Entity\Reminder\Reminder;
use App\Entity\Reminder\ReminderEvent;
use App\Tests\Support\CatalogueWebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Reminders through the pages: an owner adds one, marks it done, sets it again
 * and deletes it; nobody else gets at it.
 */
class ReminderPagesTest extends CatalogueWebTestCase
{
    public function testARiderWithoutAVehicleIsSentToAddOneFirst(): void
    {
        $rider = $this->browser('rider');
        $rider->request('GET', '/dashboard/reminder/new?_locale=en');

        self::assertResponseRedirects('/dashboard/bike/new');
        self::assertSame(['Add a vehicle first; a reminder belongs to one.'], $this->flashes($rider));

        $crawler = $rider->request('GET', '/dashboard/reminder');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('No reminders yet.', $crawler->filter('.reminder-page')->text());
    }

    public function testRiderAddsAReminderAndSeesItInTheList(): void
    {
        $bike = $this->addBike('rider', null, 'Family car');
        $rider = $this->browser('rider');

        $crawler = $rider->request('GET', '/dashboard/reminder/new?_locale=en');
        self::assertResponseIsSuccessful();
        self::assertSame(
            ['Registration', 'Technical inspection', 'Insurance', 'Vignette'],
            $crawler->filter('datalist#reminder-titles option')->each(static fn (Crawler $option): string => $option->attr('value'))
        );
        self::assertSame('reminder-titles', $crawler->filter('#reminder_title')->attr('list'));
        self::assertSame(['Family car'], $crawler->filter('#reminder_bike option')->each(static fn (Crawler $option): string => $option->text()), 'with one vehicle there is nothing to choose');
        self::assertSame('30', $crawler->filter('#reminder_warnDays')->attr('value'));

        $day = new \DateTimeImmutable('today +20 days');
        // Typed and shown the Slovenian way, 31. 12. 2026, in English as well.
        $typed = $day->format('j. n. Y');
        $due = $day->format('Y-m-d');
        $rider->submit($crawler->selectButton('Save')->form(), [
            'reminder[title]' => 'Registration',
            'reminder[dueDate]' => $typed,
            'reminder[repeatEvery]' => '1',
            'reminder[repeatUnit]' => Reminder::UNIT_YEARS,
            'reminder[warnDays]' => '30',
            'reminder[notes]' => 'Bring the inspection report.',
        ]);
        self::assertSame(['Reminder saved.'], $this->flashes($rider));

        $reminders = $this->entityManager()->getRepository(Reminder::class)->findAll();
        self::assertCount(1, $reminders);
        self::assertSame(
            ['Registration', $due, null, 12, 30, 'Bring the inspection report.', (string) $bike->getId()],
            [$reminders[0]->getTitle(), $reminders[0]->getDueDate()->format('Y-m-d'), $reminders[0]->getDueOdometer(), $reminders[0]->getRepeatMonths(), $reminders[0]->getWarnDays(), $reminders[0]->getNotes(), (string) $reminders[0]->getBike()->getId()]
        );

        $row = $rider->request('GET', '/dashboard/reminder')->filter('.reminder')->first()->text();
        self::assertStringContainsString('Registration', $row);
        self::assertStringContainsString('Family car', $row);
        self::assertStringContainsString($typed, $row);
        self::assertStringNotContainsString($due, $row);
        self::assertStringContainsString('every year', $row);
        self::assertStringContainsString('20 days left', $row);
        // It stands under what it is, opens to be changed or deleted, and can be marked done from the list.
        $list = $rider->getCrawler();
        self::assertSame(['Due soon'], $list->filter('.reminder-page h2')->each(static fn (Crawler $heading): string => $heading->text()));
        self::assertCount(1, $list->filter('.reminder a[href$="/done"]'));
        self::assertCount(0, $list->filter('.reminder form'), 'nothing in the list deletes by a slip of the thumb');
        $page = $rider->click($list->filter('.reminder .leads__open')->link());
        self::assertSame('Edit reminder', $page->filter('h1')->text());
        self::assertCount(1, $page->filter('form[action$="/delete"] input[name="_token"]'));

        // The same page in Slovenian.
        $page = $rider->request('GET', '/dashboard/reminder?_locale=sl')->filter('.reminder-page')->text();
        self::assertStringContainsString('Opomniki', $page);
        self::assertStringContainsString('vsako leto', $page);
        self::assertStringContainsString('Kmalu', $page);
        self::assertStringNotContainsString('label.', $page);
        self::assertStringNotContainsString('title.', $page);
        self::assertStringNotContainsString('body.', $page);
        self::assertStringNotContainsString('action.', $page);
    }

    public function testWithSeveralVehiclesOneHasToBeChosen(): void
    {
        $this->addBike('rider', null, 'Family car');
        $motorcycle = $this->addBike('rider', null, 'Motorcycle');
        $rider = $this->browser('rider');

        $crawler = $rider->request('GET', '/dashboard/reminder/new?_locale=en');
        self::assertSame(['Choose a vehicle', 'Family car', 'Motorcycle'], $crawler->filter('#reminder_bike option')->each(static fn (Crawler $option): string => $option->text()));
        self::assertSame('', (string) $crawler->filter('#reminder_bike option[selected]')->attr('value'));

        // Coming from a vehicle's page, that vehicle is already chosen.
        $crawler = $rider->request('GET', '/dashboard/reminder/new?bike='.$motorcycle->getId());
        self::assertSame((string) $motorcycle->getId(), $crawler->filter('#reminder_bike option[selected]')->attr('value'));
    }

    /**
     * @dataProvider refusedForms
     */
    public function testTheFormRefusesWhatMakesNoSense(array $fields, string $expectedError): void
    {
        $this->addBike('rider', null, 'Family car');
        $rider = $this->browser('rider');
        $crawler = $rider->request('GET', '/dashboard/reminder/new?_locale=en');

        $crawler = $rider->submit($crawler->selectButton('Save')->form(), $fields + [
            'reminder[title]' => 'Registration',
            'reminder[dueDate]' => '01. 01. 2030',
            'reminder[warnDays]' => '30',
        ]);

        self::assertSame(200, $rider->getResponse()->getStatusCode(), 'the form comes back');
        self::assertStringContainsString($expectedError, $crawler->filter('form')->text());
        self::assertCount(0, $this->entityManager()->getRepository(Reminder::class)->findAll());
    }

    public function refusedForms(): array
    {
        return [
            'neither date nor odometer' => [['reminder[dueDate]' => ''], 'Enter a due date, an odometer reading, or both.'],
            'a repeat without a date' => [['reminder[dueDate]' => '', 'reminder[dueOdometer]' => '40000', 'reminder[repeatEvery]' => '2'], 'A reminder that repeats needs a due date.'],
            'a repeat of a century' => [['reminder[repeatEvery]' => '100', 'reminder[repeatUnit]' => Reminder::UNIT_YEARS], 'That is too long between two reminders.'],
            'no title' => [['reminder[title]' => ''], 'This value should not be blank.'],
            'a warning of two years' => [['reminder[warnDays]' => '730'], 'This value should be between 0 and 365.'],
            'a negative odometer' => [['reminder[dueOdometer]' => '-5'], 'This value should be between 0 and 9999999.'],
        ];
    }

    public function testDoneRecordsTheCostAndMovesItToTheNextDate(): void
    {
        $bike = $this->addBike('rider', null, 'Family car');
        $due = new \DateTimeImmutable('today +10 days');
        $reminder = $this->addReminder($bike, 'Insurance', $due->format('Y-m-d'), null, 12);
        $rider = $this->browser('rider');

        $crawler = $rider->request('GET', '/dashboard/reminder/'.$reminder->getId().'/done?_locale=en');
        self::assertResponseIsSuccessful();
        $next = $due->modify('+1 year')->format('j. n. Y');
        self::assertSame((new \DateTimeImmutable('today'))->format('j. n. Y'), $crawler->filter('#reminder_done_date')->attr('value'));
        self::assertSame($next, $crawler->filter('#reminder_done_nextDueDate')->attr('value'), 'the next date is offered, a year after the one it was due on');
        self::assertStringContainsString('Due soon', $crawler->filter('.reminder-page')->text());

        // A next date that is not after the day it was done is refused.
        $refused = $rider->submit($crawler->selectButton('Done')->form(), ['reminder_done[nextDueDate]' => (new \DateTimeImmutable('today'))->format('j. n. Y')]);
        self::assertStringContainsString('The next date has to be after the day it was done.', $refused->filter('form')->text());
        self::assertCount(0, $this->entityManager()->getRepository(ReminderEvent::class)->findAll());

        $rider->submit($crawler->selectButton('Done')->form(), [
            'reminder_done[cost]' => '312.40',
            'reminder_done[odometer]' => '10450',
            'reminder_done[notes]' => 'Policy 123',
        ]);
        self::assertSame(['Recorded. The reminder moved to its next date.'], $this->flashes($rider));

        $saved = $this->reload(Reminder::class, $reminder);
        self::assertTrue($saved->isActive());
        self::assertSame($next, $saved->getDueDate()->format('j. n. Y'));
        self::assertCount(1, $saved->getEvents());
        self::assertSame([312.4, 10450, 'Policy 123'], [$saved->getLastEvent()->getCost(), $saved->getLastEvent()->getOdometer(), $saved->getLastEvent()->getNotes()]);
        self::assertSame(10000, $saved->getBike()->getOdometer(), 'the odometer of the vehicle comes from its fuel and service entries only');

        $page = $rider->request('GET', '/dashboard/reminder')->filter('.reminder-page')->text();
        self::assertStringContainsString($next, $page);
        self::assertStringContainsString('On schedule', $page);
        self::assertStringContainsString('Costs recorded with reminders: 312.40', $page);

        // The cost counts on the vehicle.
        $costs = $rider->request('GET', '/dashboard/bike/'.$bike->getId().'/details')->filter('.facts')->last()->filter('div')->each(static fn ($line): string => $line->filter('dt')->text().' '.$line->filter('dd')->text());
        self::assertContains("Reminders 312.40\u{00A0}€", $costs);
        self::assertContains("Total 312.40\u{00A0}€", $costs);
        self::assertSame(312.4, $this->reload(Bike::class, $bike)->getTotalRunningCosts());
    }

    public function testDoneWithoutANextDateFinishesItAndItCanBeSetAgain(): void
    {
        $bike = $this->addBike('rider', null, 'Family car');
        $reminder = $this->addReminder($bike, 'Sell the old tyres', 'today -3 days');
        $rider = $this->browser('rider');

        $crawler = $rider->request('GET', '/dashboard/reminder/'.$reminder->getId().'/done?_locale=en');
        self::assertSame('', (string) $crawler->filter('#reminder_done_nextDueDate')->attr('value'), 'it does not repeat, so no next date is offered');
        self::assertStringContainsString('overdue by 3 days', $crawler->filter('.reminder-page')->text());
        $rider->submit($crawler->selectButton('Done')->form(), ['reminder_done[cost]' => '']);
        self::assertSame(['Recorded. The reminder is finished.'], $this->flashes($rider));

        $saved = $this->reload(Reminder::class, $reminder);
        self::assertFalse($saved->isActive());
        self::assertSame(0.0, $saved->getLastEvent()->getCost());

        $crawler = $rider->request('GET', '/dashboard/reminder');
        self::assertCount(0, $crawler->filter('.reminders:not(.reminders--finished) .reminder'));
        $finished = $crawler->filter('.reminders--finished .reminder');
        self::assertCount(1, $finished);
        self::assertStringContainsString('Sell the old tyres', $finished->text());
        self::assertStringContainsString((new \DateTimeImmutable('today'))->format('j. n. Y'), $finished->text());

        // Done twice is not possible.
        $rider->request('GET', '/dashboard/reminder/'.$reminder->getId().'/done');
        self::assertSame(['This reminder is already finished.'], $this->flashes($rider));

        // "Set again" opens the form; saving it makes it due again.
        $crawler = $rider->click($rider->request('GET', '/dashboard/reminder')->selectLink('Set again')->link());
        self::assertStringContainsString('This reminder is finished. Saving it makes it due again.', $crawler->filter('.reminder-page')->text());
        $again = (new \DateTimeImmutable('today +200 days'))->format('Y-m-d');
        $rider->submit($crawler->selectButton('Save')->form(), ['reminder[dueDate]' => (new \DateTimeImmutable('today +200 days'))->format('j. n. Y')]);
        self::assertSame(['Reminder saved.'], $this->flashes($rider));

        $saved = $this->reload(Reminder::class, $reminder);
        self::assertTrue($saved->isActive());
        self::assertSame($again, $saved->getDueDate()->format('Y-m-d'));
        self::assertCount(1, $saved->getEvents());
    }

    public function testDeletingNeedsTheTokenAndTakesTheRecordedCostsAlong(): void
    {
        $bike = $this->addBike('rider', null, 'Family car');
        $reminder = $this->addReminder($bike, 'Vignette', 'today +5 days', null, 12);
        $kept = $this->addReminder($bike, 'Insurance', 'today +50 days', null, 12);
        $rider = $this->browser('rider');
        $crawler = $rider->request('GET', '/dashboard/reminder/'.$reminder->getId().'/done?_locale=en');
        $rider->submit($crawler->selectButton('Done')->form(), ['reminder_done[cost]' => '67.50']);
        self::assertSame(67.5, $this->reload(Bike::class, $bike)->getTotalOtherCosts());

        $rider->request('POST', '/dashboard/reminder/'.$reminder->getId().'/delete', ['_token' => 'made-up']);
        self::assertResponseStatusCodeSame(403);
        self::assertNotNull($this->reload(Reminder::class, $reminder));

        $crawler = $rider->request('GET', '/dashboard/reminder/'.$reminder->getId().'/edit');
        $form = $crawler->filter('form[action$="/'.$reminder->getId().'/delete"]');
        self::assertStringContainsString('costs included', $form->attr('data-confirm'), 'the browser asks before it is sent');
        $rider->submit($form->form());
        self::assertSame(['Reminder deleted.'], $this->flashes($rider));

        self::assertNull($this->reload(Reminder::class, $reminder));
        self::assertCount(0, $this->entityManager()->getRepository(ReminderEvent::class)->findAll());
        self::assertNotNull($this->reload(Reminder::class, $kept));
        self::assertSame(0.0, $this->reload(Bike::class, $bike)->getTotalOtherCosts());
    }

    public function testRemindersOfAnotherRiderAreOutOfReach(): void
    {
        $bike = $this->addBike('rider', null, 'Family car');
        $reminder = $this->addReminder($bike, 'Registration', 'today +5 days');
        $othersBike = $this->addBike('other-rider', null, 'Their bike');
        $base = '/dashboard/reminder/'.$reminder->getId();

        $other = $this->browser('other-rider');
        $page = $other->request('GET', '/dashboard/reminder?_locale=en')->filter('.reminder-page')->text();
        self::assertStringNotContainsString('Registration', $page);
        self::assertCount(0, $other->getCrawler()->filter('.reminder'));

        foreach ([['GET', '/edit'], ['POST', '/edit'], ['GET', '/done'], ['POST', '/done'], ['POST', '/delete']] as [$method, $path]) {
            $other->request($method, $base.$path);
            self::assertResponseStatusCodeSame(403, $method.' '.$path);
        }

        // Asking for the list of somebody else's vehicle shows one's own list.
        $page = $other->request('GET', '/dashboard/reminder?bike='.$bike->getId())->filter('.reminder-page')->text();
        self::assertStringNotContainsString('Registration', $page);
        self::assertStringNotContainsString('Family car', $page);

        // A reminder cannot be put on somebody else's vehicle.
        $crawler = $other->request('GET', '/dashboard/reminder/new');
        $form = $crawler->selectButton('Save')->form();
        $values = $form->getPhpValues();
        $values['reminder']['bike'] = (string) $bike->getId();
        $values['reminder']['title'] = 'Planted';
        $values['reminder']['dueDate'] = '1. 1. 2030';
        $other->request('POST', '/dashboard/reminder/new', $values);
        self::assertSame(200, $other->getResponse()->getStatusCode());
        self::assertCount(1, $this->entityManager()->getRepository(Reminder::class)->findAll());
        self::assertCount(0, $this->reload(Bike::class, $othersBike)->getReminders());

        $saved = $this->reload(Reminder::class, $reminder);
        self::assertSame('Registration', $saved->getTitle());
        self::assertTrue($saved->isActive());
        self::assertCount(0, $saved->getEvents());

        // An administrator is not the owner either.
        $admin = $this->browser('admin');
        $admin->request('GET', $base.'/edit');
        self::assertResponseStatusCodeSame(403);
    }

    public function testSignedOutVisitorsAreSentToLogin(): void
    {
        $bike = $this->addBike('rider', null, 'Family car');
        $reminder = $this->addReminder($bike, 'Registration', 'today +5 days');

        $visitor = $this->browser(null);
        foreach ([['GET', '/dashboard/reminder'], ['GET', '/dashboard/reminder/new'], ['GET', '/dashboard/reminder/'.$reminder->getId().'/edit'], ['POST', '/dashboard/reminder/'.$reminder->getId().'/delete']] as [$method, $url]) {
            $visitor->request($method, $url);
            self::assertTrue($visitor->getResponse()->isRedirect(), $method.' '.$url);
            self::assertStringContainsString('/login', (string) $visitor->getResponse()->headers->get('Location'), $method.' '.$url);
        }
        self::assertNotNull($this->reload(Reminder::class, $reminder));
    }

    public function testTheListCanBeNarrowedToOneVehicleAndIsOrderedByUrgency(): void
    {
        $car = $this->addBike('rider', null, 'Family car');
        $motorcycle = $this->addBike('rider', null, 'Motorcycle');
        $this->addReminder($car, 'Insurance', 'today +200 days');
        $this->addReminder($car, 'Vignette', 'today -2 days');
        $this->addReminder($motorcycle, 'Registration', 'today +10 days');
        $this->addReminder($motorcycle, 'Valve check', null, 9000);     // the vehicle stands at 10,000 km
        $rider = $this->browser('rider');

        $titles = static fn (Crawler $page): array => $page->filter('.reminders:not(.reminders--finished) .leads__open')->each(static fn (Crawler $title): string => $title->text());

        $all = $rider->request('GET', '/dashboard/reminder?_locale=en');
        // Overdue first; among those, the ones with a date before the ones nobody can date.
        self::assertSame(['Vignette', 'Valve check', 'Registration', 'Insurance'], $titles($all));
        self::assertStringContainsString('overdue by 2 days', $all->filter('.reminder')->eq(0)->text());
        self::assertSame(['Overdue', 'Due soon', 'On schedule'], $all->filter('.reminder-page h2')->each(static fn (Crawler $heading): string => $heading->text()));
        self::assertStringContainsString('overdue by 1,000 km', $all->filter('.reminder')->eq(1)->text());

        $onlyCar = $rider->request('GET', '/dashboard/reminder?bike='.$car->getId());
        self::assertSame(['Vignette', 'Insurance'], $titles($onlyCar));
        self::assertSame('Family car', $onlyCar->filter('.vehicle-tabs [aria-current]')->text());
    }

    public function testEditingKeepsTheReminderOnItsVehicle(): void
    {
        $car = $this->addBike('rider', null, 'Family car');
        $motorcycle = $this->addBike('rider', null, 'Motorcycle');
        $reminder = $this->addReminder($car, 'Registration', 'today +5 days', null, 12);
        $rider = $this->browser('rider');

        $crawler = $rider->request('GET', '/dashboard/reminder/'.$reminder->getId().'/edit?_locale=en');
        self::assertResponseIsSuccessful();
        self::assertSame(['Family car'], $crawler->filter('#reminder_bike option')->each(static fn (Crawler $option): string => $option->text()));
        self::assertSame('1', $crawler->filter('#reminder_repeatEvery')->attr('value'));
        self::assertSame(Reminder::UNIT_YEARS, $crawler->filter('#reminder_repeatUnit option[selected]')->attr('value'));

        $form = $crawler->selectButton('Save')->form();
        $values = $form->getPhpValues();
        $values['reminder']['bike'] = (string) $motorcycle->getId();
        $values['reminder']['title'] = 'Moved';
        $rider->request('POST', '/dashboard/reminder/'.$reminder->getId().'/edit', $values);
        self::assertSame(200, $rider->getResponse()->getStatusCode(), 'another vehicle is not on offer');

        $rider->submit($form, ['reminder[title]' => 'Registration and tax', 'reminder[repeatEvery]' => '6', 'reminder[repeatUnit]' => Reminder::UNIT_MONTHS, 'reminder[dueOdometer]' => '15000']);
        self::assertSame(['Reminder saved.'], $this->flashes($rider));

        $saved = $this->reload(Reminder::class, $reminder);
        self::assertSame(['Registration and tax', 6, 15000, (string) $car->getId()], [$saved->getTitle(), $saved->getRepeatMonths(), $saved->getDueOdometer(), (string) $saved->getBike()->getId()]);
    }
}
