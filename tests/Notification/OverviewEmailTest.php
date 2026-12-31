<?php

namespace App\Tests\Notification;

use App\Entity\Bike\Bike;
use App\Notification\OverviewBuilder;

/**
 * The monthly and yearly overview: what the figures are, when it goes out, and
 * that it goes out once.
 */
class OverviewEmailTest extends NotificationTestCase
{
    /** The first day of this month: the day the overview of last month is due. */
    private \DateTimeImmutable $first;

    /** The first day of last month. */
    private \DateTimeImmutable $last;

    protected function setUp(): void
    {
        parent::setUp();

        $this->first = new \DateTimeImmutable('first day of this month midnight');
        $this->last = $this->first->modify('-1 month');
    }

    public function testTheMonthlyOverviewAddsUpWhatWasRecordedInTheMonthBefore(): void
    {
        $this->settings('rider', false, true);
        $bike = $this->lastMonthOf('rider', 'Berlingo');

        $run = $this->send(['--date' => $this->first->format('Y-m-d')]);

        self::assertSame(0, $run->getStatusCode(), $run->getDisplay());
        $mails = $this->mails();
        self::assertCount(1, $mails);
        $month = (new \IntlDateFormatter('en', \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, null, null, 'LLLL y'))->format($this->last);
        self::assertSame('BikeLog: '.$month.' in figures', $mails[0]->getSubject());

        $text = (string) $mails[0]->getTextBody();
        self::assertStringContainsString($month, $text);
        self::assertStringContainsString("Berlingo\n", $text);
        // 10,000 at the start, 10,950 at the last entry of the month.
        self::assertStringContainsString('Distance: 950 km', $text);
        self::assertStringContainsString('Refuelings: 2', $text);
        self::assertStringContainsString('Fuel: 50.00 l', $text);
        // Only the second fill-up has a distance to measure against: 20 l over 400 km.
        self::assertStringContainsString('Consumption: 5.00 l/100 km', $text);
        self::assertStringContainsString("Fuel cost: 75.50\u{00A0}€", $text);
        self::assertStringContainsString('Maintenance entries: 1', $text);
        self::assertStringContainsString("Maintenance cost: 10.00\u{00A0}€", $text);
        self::assertStringContainsString("Other costs: 38.50\u{00A0}€", $text);
        self::assertStringContainsString("Total cost: 124.00\u{00A0}€", $text);
        self::assertStringNotContainsString('All vehicles', $text, 'One vehicle needs no sum.');
        self::assertStringContainsString('Total cost', (string) $mails[0]->getHtmlBody());
        self::assertSame(['monthly '.$this->last->format('Y-m')], $this->recorded('rider'));

        self::assertInstanceOf(Bike::class, $bike);
    }

    public function testItGoesOutOnceOnTheFirstRunInTheFirstDaysOfTheMonth(): void
    {
        $this->settings('rider', false, true);
        $this->lastMonthOf('rider', 'Berlingo');

        // The server was down on the 1st and 2nd: the 3rd still sends it.
        $this->send(['--date' => $this->first->modify('+2 days')->format('Y-m-d')]);
        self::assertCount(1, $this->mails());

        $this->send(['--date' => $this->first->modify('+3 days')->format('Y-m-d')]);
        self::assertCount(0, $this->mails(), 'Not a second time.');
    }

    public function testAfterTheFirstSevenDaysTheMonthIsLeftAlone(): void
    {
        $this->settings('rider', false, true);
        $this->lastMonthOf('rider', 'Berlingo');

        $this->send(['--date' => $this->first->modify('+7 days')->format('Y-m-d')]);
        self::assertCount(0, $this->mails(), 'The 8th is too late.');

        $this->send(['--date' => $this->first->modify('+6 days')->format('Y-m-d')]);
        self::assertCount(1, $this->mails(), 'The 7th is the last day.');
    }

    public function testAMonthInWhichNothingWasRecordedGetsNoOverview(): void
    {
        $this->settings('rider', false, true);
        $bike = $this->vehicle('rider', 'Berlingo');
        // Something this month and something two months ago, nothing in between.
        $this->refuel($bike, $this->last->modify('-20 days')->format('Y-m-d'), 10300, 20, 30);
        $this->addReminder($bike, 'Registration', 'today -1 day');

        $run = $this->send(['--date' => $this->first->format('Y-m-d')]);

        self::assertCount(0, $this->mails());
        self::assertStringContainsString('Nothing to send.', $run->getDisplay());
        self::assertSame([], $this->recorded('rider'));
    }

    public function testOnlyThoseWhoAskedForTheOverviewGetIt(): void
    {
        // rider wants reminders only, other-rider wants nothing.
        $this->settings('rider', true);
        $this->lastMonthOf('rider', 'Berlingo');
        $this->lastMonthOf('other-rider', 'Vespa');

        $this->send(['--date' => $this->first->format('Y-m-d')]);

        self::assertCount(0, $this->mails());
    }

    public function testTwoVehiclesAreListedTheBusierOneFirstWithASumAndWhatIsDue(): void
    {
        $this->settings('rider', false, true);
        $car = $this->lastMonthOf('rider', 'Berlingo');
        $bike = $this->vehicle('rider', 'Tracer');
        $this->refuel($bike, $this->last->modify('+4 days')->format('Y-m-d'), 12000, 12, 20);
        $this->vehicle('rider', 'Parked all month');
        $this->addReminder($car, 'Inspection', $this->first->modify('-2 days')->format('Y-m-d'));
        $this->addReminder($car, 'Vignette', $this->first->modify('+90 days')->format('Y-m-d'));

        $this->send(['--date' => $this->first->format('Y-m-d')]);

        $mails = $this->mails();
        self::assertCount(1, $mails);
        $text = (string) $mails[0]->getTextBody();
        self::assertLessThan(strpos($text, 'Berlingo'), strpos($text, 'Tracer'), 'Tracer covered 2,000 km, Berlingo 950.');
        self::assertStringNotContainsString('Parked all month', $text);
        self::assertStringContainsString("All vehicles\n  Distance: 2,950 km", $text);
        self::assertStringContainsString("Total cost: 144.00\u{00A0}€", $text);
        self::assertMatchesRegularExpression('/NEEDS ATTENTION\n- Inspection \(Berlingo\) - Overdue\n\s+Overdue by 2 days/', $text);
        self::assertMatchesRegularExpression('/COMING UP\n- Vignette \(Berlingo\)\n\s+Due in 90 days/', $text);
    }

    public function testTheMonthBeforeIsNamedForComparisonWhenItHadAnything(): void
    {
        $this->settings('rider', false, true);
        $bike = $this->vehicle('rider', 'Berlingo');
        $this->refuel($bike, $this->last->modify('-10 days')->format('Y-m-d'), 10600, 30, 45.25);
        $this->refuel($bike, $this->last->modify('+10 days')->format('Y-m-d'), 11000, 20, 30);

        $this->send(['--date' => $this->first->format('Y-m-d')]);

        $text = (string) $this->mails()[0]->getTextBody();
        self::assertStringContainsString('Distance: 400 km', $text);
        self::assertStringContainsString("The month before: 600 km, 45.25\u{00A0}€.", $text);
    }

    public function testADayCountsForTheMonthItIsIn(): void
    {
        $bike = $this->vehicle('rider', 'Berlingo');
        $this->refuel($bike, $this->last->modify('-1 day')->format('Y-m-d'), 10100, 10, 15);
        $this->refuel($bike, $this->last->format('Y-m-d'), 10200, 10, 16);
        $this->refuel($bike, $this->first->modify('-1 day')->format('Y-m-d'), 10500, 10, 17);
        if ($this->first <= new \DateTimeImmutable('today')) {
            $this->refuel($bike, $this->first->format('Y-m-d'), 10900, 10, 18);
        }

        $figures = (new OverviewBuilder())->month($this->user('rider'), $this->last->modify('+12 days'))->vehicles[0];

        self::assertSame(2, $figures->refuelings, 'The first and the last day of the month, not the days around it.');
        self::assertSame(400, $figures->distance);
        self::assertEqualsWithDelta(33.0, $figures->fuelCost, 0.001);
        self::assertEqualsWithDelta(5.0, (float) $figures->consumption, 0.001, '20 l over the 400 km the two fill-ups measure.');
    }

    public function testAPartlyFilledTankCountsInTheMonthOfTheNextFullOne(): void
    {
        $bike = $this->vehicle('rider', 'Berlingo');
        $this->refuel($bike, $this->last->modify('-9 days')->format('Y-m-d'), 10100, 10, 15);
        $this->refuel($bike, $this->last->modify('-2 days')->format('Y-m-d'), 10300, 5, 8, false);
        $this->refuel($bike, $this->last->modify('+2 days')->format('Y-m-d'), 10500, 19, 28);
        $this->refuel($bike, $this->last->modify('+9 days')->format('Y-m-d'), 10700, 6, 9, false);

        $builder = new OverviewBuilder();
        $before = $builder->month($this->user('rider'), $this->last->modify('-12 days'))->vehicles[0];
        self::assertNull($before->consumption, 'Its only full tank has nothing before it to measure from.');
        self::assertEqualsWithDelta(15.0, $before->fuel, 0.001, 'What was bought stays in the month it was bought in.');

        $figures = $builder->month($this->user('rider'), $this->last->modify('+12 days'))->vehicles[0];
        self::assertEqualsWithDelta(25.0, $figures->fuel, 0.001);
        self::assertEqualsWithDelta(6.0, (float) $figures->consumption, 0.001, '5 + 19 litres over the 400 km between the two full tanks.');
    }

    public function testTheYearlyOverviewGoesOutInJanuaryForTheYearBefore(): void
    {
        $this->settings('rider', false, false, true);
        $year = (int) date('Y') - 1;
        $bike = $this->vehicle('rider', 'Berlingo');
        $this->refuel($bike, $year.'-03-10', 12000, 40, 60);
        $this->refuel($bike, $year.'-09-10', 19500, 45, 70);

        // Any other month: nothing.
        $this->send(['--date' => ($year + 1).'-02-01']);
        self::assertCount(0, $this->mails());

        $run = $this->send(['--date' => ($year + 1).'-01-01']);

        self::assertSame(0, $run->getStatusCode(), $run->getDisplay());
        $mails = $this->mails();
        self::assertCount(1, $mails);
        self::assertSame('BikeLog: '.$year.' in figures', $mails[0]->getSubject());
        $text = (string) $mails[0]->getTextBody();
        self::assertStringContainsString('Distance: 9,500 km', $text);
        self::assertStringContainsString('Refuelings: 2', $text);
        self::assertStringContainsString("Total cost: 130.00\u{00A0}€", $text);
        self::assertSame(['yearly '.$year], $this->recorded('rider'));

        $this->send(['--date' => ($year + 1).'-01-20']);
        self::assertCount(0, $this->mails(), 'Once in January.');
    }

    public function testInJanuaryAUserWhoAskedForBothGetsBothAndInSlovenianIfChosen(): void
    {
        $this->settings('rider', false, true, true, 'sl');
        $year = (int) date('Y') - 1;
        $bike = $this->vehicle('rider', 'Berlingo');
        $this->refuel($bike, $year.'-11-10', 12000, 40, 60);
        $this->refuel($bike, $year.'-12-10', 12800, 45, 1234.5);

        $this->send(['--date' => ($year + 1).'-01-02']);

        $subjects = array_map(static fn ($mail): string => (string) $mail->getSubject(), $this->mails());
        self::assertSame(['BikeLog: december '.$year.' v številkah', 'BikeLog: leto '.$year.' v številkah'], $subjects);
        self::assertSame(['monthly '.$year.'-12', 'yearly '.$year], $this->recorded('rider'));
    }

    public function testFiguresAreWrittenTheWayTheReadersLanguageWritesThem(): void
    {
        $this->settings('rider', false, false, true, 'sl');
        $year = (int) date('Y') - 1;
        $bike = $this->vehicle('rider', 'Berlingo');
        $this->refuel($bike, $year.'-11-10', 12000, 40, 60);
        $this->refuel($bike, $year.'-12-10', 13250, 45.5, 1234.5);

        $this->send(['--date' => ($year + 1).'-01-02']);

        $text = (string) $this->mails()[0]->getTextBody();
        self::assertStringContainsString('Razdalja: 3.250 km', $text);
        self::assertStringContainsString('Gorivo: 85,50 l', $text);
        self::assertMatchesRegularExpression('/Skupni strošek: 1\.294,50\s€/u', $text);
    }

    /**
     * A vehicle with a month behind it: two fill-ups, one service and one
     * reminder marked done, all in last month.
     */
    private function lastMonthOf(string $owner, string $nickname): Bike
    {
        $bike = $this->vehicle($owner, $nickname);
        $this->refuel($bike, $this->last->modify('+2 days')->format('Y-m-d'), 10500, 30, 45.5);
        $this->refuel($bike, $this->last->modify('+12 days')->format('Y-m-d'), 10900, 20, 30);
        $this->addService($bike, $this->last->modify('+15 days')->format('Y-m-d'), 10950, [$this->addTask('Change engine oil '.$nickname)]);
        $reminder = $this->addReminder($bike, 'Insurance', $this->last->modify('+20 days')->format('Y-m-d'), null, 12);
        $this->done($reminder, $this->last->modify('+18 days')->format('Y-m-d'), 38.5, $this->last->modify('+1 year +20 days')->format('Y-m-d'));

        return $bike;
    }
}
