<?php

namespace App\Tests\Controller\Bike;

use App\Entity\Bike\Bike;
use App\Entity\Maintenance\Maintenance;
use App\Entity\Receipt\Receipt;
use App\Entity\Reminder\Reminder;
use App\Entity\Reminder\ReminderDoneCommand;
use App\Tests\Support\CatalogueWebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The service book of a vehicle, to print or to hand to a buyer.
 */
class ServiceBookTest extends CatalogueWebTestCase
{
    public function testItTellsTheHistoryFromTheFirstServiceOn(): void
    {
        $bike = $this->vehicleWithHistory();
        $page = $this->book($bike);

        self::assertSame(['Oil change', 'Brake pads'], $this->column($page, 0, 'td:nth-child(3) .logbook__line:first-child'), 'The oldest service comes first.');
        self::assertStringContainsString('11,000 km', $page->filter('.logbook__table')->first()->text());
        self::assertStringContainsString('Home garage', $page->filter('.logbook__table')->first()->text());
        self::assertStringContainsString('Both sides', $page->filter('.logbook')->text(), 'Comments are shown unless they are switched off.');
        self::assertStringContainsString('1 receipt kept', $page->filter('.logbook')->text());
        self::assertSame('Inspection', $page->filter('.logbook__table')->eq(1)->filter('td:nth-child(3)')->text());
    }

    public function testWhatIsPrivateIsNotShownUntilItIsChosen(): void
    {
        $bike = $this->vehicleWithHistory();
        $text = $this->book($bike)->filter('.logbook')->text();

        self::assertStringNotContainsString('€', $text);
        self::assertDoesNotMatchRegularExpression('/\b1,000\b/', $text, 'What the vehicle was bought for is nobody\'s business.');
        self::assertStringNotContainsString('Policy 12345', $text, 'The notes on what was done for a reminder are for the owner.');
        self::assertStringNotContainsString('Rider Tester', $text);
        self::assertStringNotContainsString('l/100 km', $text);
        self::assertCount(0, $this->book($bike)->filter('.logbook__receipt'));
    }

    public function testItShowsWhatIsTicked(): void
    {
        $bike = $this->vehicleWithHistory();
        $page = $this->book($bike, ['chosen' => 1, 'costs' => 1, 'fuel' => 1, 'receipts' => 1]);
        $text = $page->filter('.logbook')->text();

        self::assertSame("20.00\u{00A0}€", $page->filter('.logbook__total td')->text());
        self::assertStringNotContainsString('Both sides', $text, 'Comments have no tick.');
        self::assertStringNotContainsString('Inspection', $text, 'Neither have inspections.');
        self::assertStringContainsString('12.50 l', $text);
        self::assertCount(1, $page->filter('.logbook__receipt'));
        self::assertSame(['costs', 'fuel', 'receipts'], $page->filter('.logbook-tools input[checked]')->each(static fn (Crawler $box): string => $box->attr('name')));
    }

    public function testAVehicleWithoutHistoryHasABookToo(): void
    {
        $bike = $this->addBike('rider', null, 'Tracer');
        $page = $this->book($bike, ['chosen' => 1, 'costs' => 1, 'fuel' => 1, 'records' => 1, 'receipts' => 1]);

        self::assertStringContainsString('Tracer', $page->filter('.logbook')->text());
        self::assertCount(0, $page->filter('.logbook__table'));
        self::assertStringContainsString('Tracer', $page->filter('title')->text(), 'The name a browser proposes for the PDF.');
    }

    public function testItCanBeReachedFromThePagesOfTheVehicle(): void
    {
        $bike = $this->addBike('rider', null);
        $rider = $this->browserInEnglish('rider');
        $book = '/dashboard/bike/'.$bike->getId().'/book';

        foreach (['services', 'details'] as $page) {
            $links = $rider->request('GET', '/dashboard/bike/'.$bike->getId().'/'.$page)->filter('#main_container a')->each(static fn (Crawler $link): string => (string) $link->attr('href'));
            self::assertContains($book, $links, $page);
        }
    }

    public function testItIsForTheOwnerOnly(): void
    {
        $bike = $this->vehicleWithHistory();

        foreach (['other-rider', 'admin'] as $username) {
            $this->browser($username)->request('GET', '/dashboard/bike/'.$bike->getId().'/book');
            self::assertResponseStatusCodeSame(403, $username);
        }
        $this->browser(null)->request('GET', '/dashboard/bike/'.$bike->getId().'/book');
        self::assertResponseRedirects();
    }

    /**
     * @param array<string, int> $parts
     */
    private function book(Bike $bike, array $parts = []): Crawler
    {
        $page = $this->browserInEnglish('rider')->request('GET', '/dashboard/bike/'.$bike->getId().'/book', $parts);
        self::assertResponseIsSuccessful();

        return $page;
    }

    /**
     * @return list<string>
     */
    private function column(Crawler $page, int $table, string $cell): array
    {
        return $page->filter('.logbook__table')->eq($table)->filter('tbody tr')->each(static fn (Crawler $row): string => $row->filter($cell)->text());
    }

    /**
     * Two services, the later one with a comment and a receipt, an inspection and two refuellings.
     */
    private function vehicleWithHistory(): Bike
    {
        $bike = $this->addBike('rider', null, 'Tracer');
        $this->addService($bike, 'today -50 days', 11000, [$this->addTask('Oil change')]);
        $this->addService($bike, 'today -20 days', 12000, [$this->addTask('Brake pads')]);
        $this->addRefueling($bike, 'today -19 days', 12100, 12.5);
        $this->addRefueling($bike, 'today -10 days', 12400, 14);

        $later = $this->entityManager()->getRepository(Maintenance::class)->findOneBy(['odometer' => 12000]);
        $comment = new \ReflectionProperty($later, 'comment');
        $comment->setValue($later, 'Both sides');
        $later->addReceipt(new Receipt($later, 'brakes.jpg', 'image/jpeg', $bike->getOwner()));

        $reminder = $this->entityManager()->find(Reminder::class, $this->addReminder($bike, 'Inspection', 'today -5 days', null, 12)->getId());
        $done = new ReminderDoneCommand();
        $done->date = new \DateTimeImmutable('today -5 days');
        $done->nextDueDate = new \DateTimeImmutable('today +1 year');
        $done->cost = 45;
        $done->notes = 'Policy 12345';
        $reminder->markDone($done, $this->user('rider'));
        $this->entityManager()->flush();

        return $bike;
    }
}
