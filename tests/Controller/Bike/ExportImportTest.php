<?php

namespace App\Tests\Controller\Bike;

use App\Csv\CsvTable;
use App\Entity\Bike\Bike;
use App\Entity\Maintenance\Maintenance;
use App\Entity\Refueling\Refueling;
use App\Entity\Workshop\CreateWorkshopCommand;
use App\Tests\Support\CatalogueWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Refuellings and services as CSV files: out, and in after a look at what would be added.
 */
class ExportImportTest extends CatalogueWebTestCase
{
    public function testRefuellingsAreWrittenTheSlovenianWay(): void
    {
        $bike = $this->addBike('rider', null, 'Čebela');
        $this->addRefueling($bike, '2026-12-01', 11000, 12.5);
        $second = $this->addRefueling($bike, '2026-12-24', 11250, 12.5, true, false);
        (new \ReflectionProperty($second, 'comment'))->setValue($second, '=1+1');
        $this->entityManager()->flush();

        $rider = $this->browserInEnglish('rider');
        $rider->request('GET', '/dashboard/bike/'.$bike->getId().'/export/refuelings');

        self::assertResponseIsSuccessful();
        $response = $rider->getResponse();
        self::assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        self::assertMatchesRegularExpression('/^attachment; filename=cebela-refuellings-\d{4}-\d{2}-\d{2}\.csv$/', $response->headers->get('Content-Disposition'));
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $table = CsvTable::read($response->getContent());
        self::assertSame(['Date', 'Odometer (km)', 'Fuel (l)', 'Price (EUR)', 'Amount in another currency', 'Currency', 'Filled to the top', 'Previous refuelling recorded', 'Consumption (l/100 km)', 'Comment', 'Latitude', 'Longitude'], $table->header);
        self::assertSame(['1. 12. 2026', '11000', '12,50', '20,00', '', '', 'yes', 'yes', '', '', '', ''], $table->rows[2]);
        self::assertSame(['24. 12. 2026', '11250', '12,50', '20,00', '', '', 'no', 'yes', '', "'=1+1", '', ''], $table->rows[3], 'A comment is never a formula.');
    }

    public function testServicesHaveARowForEachTaskAndTheWholeInTheFirst(): void
    {
        $bike = $this->addBike('rider', null);
        $this->addService($bike, 'today -20 days', 11000, [$this->addTask('Oil change', null, ['sl' => 'Menjava olja']), $this->addTask('Brake pads', null, ['sl' => 'Zavorne ploščice'])]);
        $service = $this->entityManager()->getRepository(Maintenance::class)->findOneBy([]);
        (new \ReflectionProperty($service, 'unspecifiedCosts'))->setValue($service, 7.5);
        (new \ReflectionProperty($service, 'comment'))->setValue($service, 'Before the trip');
        $this->entityManager()->flush();

        $rider = $this->browser('rider');
        $rider->request('GET', '/dashboard/bike/'.$bike->getId().'/export/services');

        $table = CsvTable::read($rider->getResponse()->getContent());
        self::assertSame(['Servis', 'Datum', 'Števec (km)', 'Opravilo', 'Opomba k opravilu', 'Strošek (EUR)', 'Drugi stroški (EUR)', 'Delavnica', 'Porabljen čas (h)', 'Komentar'], $table->header);
        self::assertCount(2, $table->rows);
        self::assertSame(['1', $service->getDateString(), '11000'], array_slice($table->rows[2], 0, 3));
        self::assertEqualsCanonicalizing(['Menjava olja', 'Zavorne ploščice'], array_column($table->rows, 3));
        self::assertSame(['10,00', '7,50', 'Home garage', '1,00', 'Before the trip'], array_slice($table->rows[2], 5));
        self::assertSame(['10,00', '', 'Home garage', '', ''], array_slice($table->rows[3], 5), 'So that a column can be added up.');
    }

    public function testWhatIsExportedCanBeImportedIntoAnotherVehicle(): void
    {
        $from = $this->addBike('rider', null, 'Old');
        $this->addRefueling($from, 'today -30 days', 11000, 12.5);
        $this->addRefueling($from, 'today -20 days', 11250, 12.5);
        $this->addRefueling($from, 'today -12 days', 11900, 12.5, false);
        $this->addRefueling($from, 'today -10 days', 12000, 2.2, true, false);
        $this->addRefueling($from, 'today -9 days', 12100, 9.8);
        // Two of them abroad, one of which has no euros yet.
        $this->entityManager()->getConnection()->executeStatement("UPDATE refueling SET paid_amount = 6201, paid_currency = 'HUF', price = NULL WHERE odometer = 11250");
        $this->entityManager()->getConnection()->executeStatement("UPDATE refueling SET paid_amount = 18.5, paid_currency = 'CHF' WHERE odometer = 11900");
        $this->addService($from, 'today -8 days', 12100, [$this->addTask('Oil change', null, ['sl' => 'Menjava olja']), $this->addTask('Brake pads')]);
        // A note, and a job in words of its own that a spreadsheet must not work out.
        $jobs = $this->entityManager()->getRepository(Maintenance::class)->findOneBy([])->getTasksInOrder();
        (new \ReflectionProperty($jobs[0], 'comment'))->setValue($jobs[0], 'Brembo sinter');
        (new \ReflectionProperty($jobs[1], 'comment'))->setValue($jobs[1], '-0.3 bar on the left');
        (new \ReflectionProperty($jobs[1], 'task'))->setValue($jobs[1], null);
        $this->entityManager()->flush();
        $to = $this->addBike('rider', null, 'New');
        $rider = $this->browserInEnglish('rider');

        foreach (['refuelings' => '5 refuellings added.', 'services' => '1 service added.'] as $kind => $said) {
            $rider->request('GET', '/dashboard/bike/'.$from->getId().'/export/'.$kind);
            $csv = $rider->getResponse()->getContent();
            $page = $this->send($rider, $to, $csv);
            self::assertSame([$said], $this->confirm($rider, $page));

            $rider->request('GET', '/dashboard/bike/'.$to->getId().'/export/'.$kind);
            self::assertSame($csv, $rider->getResponse()->getContent(), 'What comes out of the other vehicle is the same file.');

            $page = $this->send($rider, $to, $csv);
            self::assertCount(0, $page->filter('input[name="content"]'), 'A second time there is nothing to add.');
        }
        self::assertSame(12100, $this->reload(Bike::class, $to)->getOdometer());
    }

    public function testAFileWithOneAmountAndACurrencyMeansThatCurrency(): void
    {
        $bike = $this->addBike('rider', null);
        $rider = $this->browserInEnglish('rider');

        $page = $this->send($rider, $bike, "Date;Odometer;Litres;Price;Currency\n{$this->day(-9)};11000;12,45;7719,50;huf\n{$this->day(-5)};11200;12,45;19,90;EUR\n");
        self::assertStringContainsString("7,719.50\u{00A0}HUF", $page->filter('.import-entries')->text());
        self::assertSame(['2 refuellings added.'], $this->confirm($rider, $page));

        [$abroad, $atHome] = $this->entityManager()->getRepository(Refueling::class)->findBy([], ['odometer' => 'ASC']);
        self::assertSame([7719.5, 'HUF', null], [$abroad->getPaidAmount(), $abroad->getPaidCurrency(), $abroad->getPrice()]);
        self::assertSame([19.9, 'EUR'], [$atHome->getPrice(), $atHome->getPaidCurrency()]);
    }

    /**
     * @dataProvider wrongCurrencies
     */
    public function testACurrencyThatIsNotKnownIsSaid(string $amount, string $currency, string $said): void
    {
        $bike = $this->addBike('rider', null);
        $page = $this->send($this->browserInEnglish('rider'), $bike, "Date;Odometer;Litres;Price;Amount in another currency;Currency\n{$this->day(-9)};11000;12,45;;$amount;$currency\n");

        self::assertStringContainsString($said, $page->filter('.import-entry__remark')->text());
        self::assertCount(0, $page->filter('input[name="content"]'));
    }

    public function wrongCurrencies(): iterable
    {
        yield 'none next to the amount' => ['7719', '', 'Missing: Currency'];
        yield 'one that does not exist' => ['7719', 'XYZ', 'XYZ'];
    }

    public function testNothingIsSavedBeforeItIsConfirmed(): void
    {
        $bike = $this->addBike('rider', null);
        $rider = $this->browserInEnglish('rider');

        $page = $this->send($rider, $bike, "Datum;Stanje števca;Litri;Cena\n{$this->day(-5)};11000;12,45;1.019,90\n");

        self::assertStringContainsString('1 new refuelling', $page->filter('.import-sums')->text());
        self::assertStringContainsString("1,019.90\u{00A0}€", $page->filter('.import-entries')->text());
        self::assertSame(0, $this->entityManager()->getRepository(Refueling::class)->count([]));

        self::assertSame(['1 refuelling added.'], $this->confirm($rider, $page));
        $saved = $this->entityManager()->getRepository(Refueling::class)->findOneBy([]);
        self::assertSame([11000, 12.45, 1019.9], [$saved->getOdometer(), (float) $saved->getFuelQuantity(), (float) $saved->getPrice()]);
        self::assertTrue($saved->isTankFull());
        self::assertSame('rider', $saved->getCreatedBy()->getUsername());
    }

    public function testGoodRowsAreImportedAndTheOthersSayWhatIsWrong(): void
    {
        $bike = $this->addBike('rider', null);
        $this->addRefueling($bike, 'today -20 days', 11000);
        $future = (new \DateTimeImmutable('today +3 days'))->format('j. n. Y');
        $csv = implode("\n", [
            'Date,Odometer,Fuel,Price,Filled to the top,Comment',
            "{$this->day(-20)},11000,10,20,,recorded already",
            "{$this->day(-10)},11300,10.50,20.00,no,good",
            "{$this->day(-10)},11300,10.50,20.00,no,good again",
            "{$this->day(-9)},10900,10,20,,lower than before",
            "{$future},11900,10,20,,not yet",
            '1/2/2026,11400,10,20,,which day',
            "{$this->day(-8)},11400,,20,,no fuel",
            "{$this->day(-7)},11500,ten,20,,a word",
            "{$this->day(-6)},11600,10,20,half,neither",
            "{$this->day(-5)},19000,10,20,,a slip of the finger",
            "{$this->day(-4)},11700,10,20,,good",
            "{$this->day(-3)},11800,10,20,,good",
        ])."\n";
        $rider = $this->browserInEnglish('rider');

        $page = $this->send($rider, $bike, $csv);

        $remarks = $page->filter('.import-entry')->each(static fn (Crawler $entry): string => $entry->filter('.import-entry__end small')->text().': '.implode(' ', $entry->filter('.import-entry__remark')->each(static fn (Crawler $remark): string => $remark->text())));
        self::assertContains('row 4: The same as row 3.', $remarks);
        self::assertMatchesRegularExpression('/row 5: .*at least 11,000 km/', implode("\n", $remarks));
        self::assertContains('row 6: The date '.$future.' is in the future.', $remarks);
        self::assertContains('row 7: The date "1/2/2026" cannot be read. Write it as 31. 12. 2026.', $remarks);
        self::assertContains('row 8: Missing: Fuel (l).', $remarks);
        self::assertContains('row 9: Fuel (l): "ten" cannot be used.', $remarks);
        self::assertContains('row 10: Filled to the top: "half" cannot be used.', $remarks);
        self::assertContains('row 11: Does not fit with row 12: 11,700 km on '.$this->day(-4), $remarks, 'The one that is in the way of the others is wrong, not the others.');
        self::assertSame('3 new refuellings 1 recorded already 8 with a mistake', $page->filter('.import-sums')->text());

        self::assertSame(['3 refuellings added.'], $this->confirm($rider, $page));
        $this->entityManager()->clear();
        $bike = $this->reload(Bike::class, $bike);
        self::assertSame([11000, 11300, 11700, 11800], array_map(static fn (Refueling $refueling): int => $refueling->getOdometer(), $bike->getRefuelingsInOrder()));
        self::assertFalse($bike->getRefuelingsInOrder()[1]->isTankFull());
        self::assertSame(11800, $bike->getOdometer());
    }

    public function testImportedRefuellingsTakeTheirPlaceInTheChain(): void
    {
        $bike = $this->addBike('rider', null);
        // The second one in the app says that some before it are missing; now they come.
        $this->addRefueling($bike, 'today -40 days', 10500, 10);
        $this->addRefueling($bike, 'today -10 days', 11500, 10, false);
        $this->addRefueling($bike, 'today -5 days', 11750, 10);
        $rider = $this->browserInEnglish('rider');

        $page = $this->send($rider, $bike, "date;odometer;fuelQuantity;price;previous refuelling recorded\n{$this->day(-30)};11000;10;20;no\n{$this->day(-20)};11250;10;20;yes\n{$this->day(-7)};11600;4;8;yes\n");
        $this->confirm($rider, $page);

        $bike = $this->reload(Bike::class, $bike);
        self::assertSame(
            [[10500, null], [11000, null], [11250, 11000], [11500, 11250], [11600, 11500], [11750, 11600]],
            array_map(static fn (Refueling $refueling): array => [$refueling->getOdometer(), $refueling->getPreviousRefueling()?->getOdometer()], $bike->getRefuelingsInOrder())
        );
        self::assertSame(4.0, round($bike->getRefuelingsInOrder()[3]->getConsumption(), 2));
    }

    public function testRowsOfOneServiceAreOneService(): void
    {
        $bike = $this->addBike('rider', null);
        $this->addService($bike, 'today -50 days', 10500, [$this->addTask('Oil change', null, ['sl' => 'Menjava olja']), $this->addTask('Brake pads')]);
        $rider = $this->browserInEnglish('rider');

        $page = $this->send($rider, $bike, implode("\n", [
            'Datum;Števec;Opravilo;Strošek;Drugi stroški;Delavnica;Porabljen čas;Komentar',
            "{$this->day(-10)};11000;menjava  OLJA;25,00;3,50;Home garage;1,5;Before the trip",
            "{$this->day(-10)};11000;Brake pads;40,00;3,50;Home garage;1,5;",
            "{$this->day(-5)};11000;Oil change;;;Home garage;;",
            "{$this->day(-4)};11100;Oil change;;2;Home garage;;",
            "{$this->day(-4)};11100;Brake pads;;3;Home garage;;",
        ])."\n");

        self::assertSame('2 new services 1 with a mistake', $page->filter('.import-sums')->text());
        self::assertStringContainsString('Other costs (EUR): the rows of one service differ (2, 3).', $page->filter('.import-entry__remark')->text());
        self::assertSame(['2 services added.'], $this->confirm($rider, $page));

        $service = $this->entityManager()->getRepository(Maintenance::class)->findOneBy(['odometer' => 11000], ['date' => 'ASC']);
        self::assertSame([2, 68.5, 1.5, 'Before the trip', 'Home garage'], [$service->getMaintenanceTasks()->count(), $service->getTotalCost(), $service->getSpentTime(), $service->getComment(), $service->getWorkshop()->getName()]);
    }

    public function testUnknownNamesAreChosenOrKeptInTheirWords(): void
    {
        $bike = $this->addBike('rider', null);
        $oil = $this->addTask('Oil change');
        $this->addService($bike, 'today -50 days', 10500, [$oil]);
        $workshop = new CreateWorkshopCommand();
        $workshop->name = 'Moto Novak';
        $novak = $this->user('admin')->createWorkshop($workshop);
        $novak->addClient($this->user('rider'), $this->user('admin'));
        $this->save($novak);
        $rider = $this->browserInEnglish('rider');

        $page = $this->send($rider, $bike, implode("\n", [
            'Date;Odometer;Task;Note on the task;Cost;Workshop',
            "{$this->day(-10)};11000;Fresh oil;10W40;25;At Novak's",
            "{$this->day(-10)};11000;Washed;by hand;5;At Novak's",
            "{$this->day(-10)};11000;;;3;At Novak's",
            "{$this->day(-5)};11200;Fresh oil;;26;Moto Novak",
        ])."\n");

        self::assertSame(['Fresh oil', 'Washed'], $page->filter('input[name^="tasks"]')->each(static fn (Crawler $field): string => $field->attr('value')), 'The one that is used most comes first.');
        self::assertSame(["At Novak's"], $page->filter('input[name^="workshops"]')->each(static fn (Crawler $field): string => $field->attr('value')));
        $form = $page->filter('input[name="content"]')->closest('form')->form();
        $form['tasks[1][is]']->select($oil->getId()->toString());
        $form['workshops[1][is]']->select($novak->getId()->toString());
        $rider->submit($form);
        self::assertSame(['2 services added.'], $this->flashes($rider));

        $service = $this->entityManager()->getRepository(Maintenance::class)->findOneBy(['odometer' => 11000]);
        $jobs = $service->getMaintenanceTasks()->map(static fn ($done): array => [$done->getTask()?->getName(), $done->getComment(), $done->getCost()])->toArray();
        self::assertEqualsCanonicalizing([['Oil change', '10W40', 25.0], [null, 'Washed; by hand', 5.0]], $jobs);
        self::assertSame([33.0, 3.0], [$service->getTotalCost(), $service->getUnspecifiedCosts()], 'What was paid for nothing in particular is not lost.');
        self::assertSame("Workshop: At Novak's", $service->getComment());
        self::assertSame('Moto Novak', $service->getWorkshop()->getName());
    }

    public function testAWorkshopOfSomeoneElseCannotBeChosen(): void
    {
        $bike = $this->addBike('rider', null);
        $this->addService($bike, 'today -50 days', 10500, [$this->addTask('Oil change')]);
        $workshop = new CreateWorkshopCommand();
        $workshop->name = 'Not yours';
        $other = $this->save($this->user('admin')->createWorkshop($workshop));
        $rider = $this->browserInEnglish('rider');
        $csv = "Date;Odometer;Task;Workshop\n{$this->day(-10)};11000;Oil change;Not yours\n";
        $token = $this->send($rider, $bike, $csv)->filter('input[name="_token"]')->last()->attr('value');

        $rider->request('POST', '/dashboard/bike/'.$bike->getId().'/import', [
            '_token' => $token,
            'content' => base64_encode($csv),
            'workshops' => [['name' => 'Not yours', 'is' => $other->getId()->toString()]],
        ]);

        self::assertSame(['1 service added.'], $this->flashes($rider));
        $service = $this->entityManager()->getRepository(Maintenance::class)->findOneBy(['odometer' => 11000]);
        self::assertNull($service->getWorkshop());
        self::assertSame('Workshop: Not yours', $service->getComment());
    }

    public function testAServiceWithoutAWorkshopWasDoneAtHome(): void
    {
        $bike = $this->addBike('rider', null);
        $rider = $this->browserInEnglish('rider');
        $page = $this->send($rider, $bike, "Date;Odometer;Task;Workshop\n{$this->day(-10)};11000;Oil;\n{$this->day(-5)};11200;Tyres;Moto Novak\n");
        self::assertStringContainsString('recorded as done at home', $page->filter('main')->text());
        self::assertSame(['2 services added.'], $this->confirm($rider, $page));

        $services = $this->entityManager()->getRepository(Maintenance::class)->findBy([], ['odometer' => 'ASC']);
        self::assertSame([null, null], [$services[0]->getWorkshop(), $services[1]->getWorkshop()]);
        self::assertSame(['', 'Workshop: Moto Novak'], [$services[0]->getComment(), $services[1]->getComment()]);

        $rider->request('GET', '/dashboard/bike/'.$bike->getId().'/export/services');
        self::assertResponseIsSuccessful();
        $file = $rider->getInternalResponse()->getContent();
        self::assertStringContainsString('11000', $file);
        $again = $this->send($rider, $bike, $file);
        self::assertSame('0 new services 2 recorded already', $again->filter('.import-sums')->text());
    }

    public function testAServiceOnADayWithAHigherReadingIsTaken(): void
    {
        // In the morning the oil, in the evening the pump: the service is the lower of the two.
        $bike = $this->addBike('rider', null);
        $this->addService($bike, 'today -50 days', 10500, [$this->addTask('Oil change')]);
        $this->addRefueling($bike, 'today -10 days', 11300);
        $rider = $this->browserInEnglish('rider');

        $page = $this->send($rider, $bike, "Date;Odometer;Task\n{$this->day(-10)};11100;Oil change\n");

        self::assertSame(['1 service added.'], $this->confirm($rider, $page));
        self::assertSame(11300, $this->reload(Bike::class, $bike)->getOdometer());
    }

    /**
     * @dataProvider unreadable
     */
    public function testAFileThatCannotBeUsedSaysWhy(string $content, string $said): void
    {
        $bike = $this->addBike('rider', null);
        $page = $this->send($this->browserInEnglish('rider'), $bike, $content);

        self::assertStringContainsString($said, $page->filter('.field--wrong')->text());
    }

    public function unreadable(): iterable
    {
        yield 'a workbook' => ["PK\x03\x04", 'Save it as CSV in Excel'];
        yield 'no columns it knows' => ["Name;Phone\nAna;1\n", 'Columns found: Name, Phone'];
        yield 'a column is missing' => ["Date;Fuel\n1. 5. 2026;10\n", 'Missing columns: Odometer (km), Price (EUR)'];
        yield 'only headings' => ["Date;Odometer;Fuel;Price\n", 'only the names of the columns'];
        yield 'nothing in it' => ["\n", 'The file is empty'];
    }

    public function testAFileHasToBeChosenAndTheTokenHasToBeRight(): void
    {
        $bike = $this->addBike('rider', null);
        $rider = $this->browserInEnglish('rider');
        $url = '/dashboard/bike/'.$bike->getId().'/import';
        $form = $rider->request('GET', $url)->filter('#bike_import form')->form();
        self::assertStringContainsString('Choose a CSV file.', $rider->submit($form)->filter('.field--wrong')->text());

        $rider->request('POST', $url, ['_token' => 'made-up', 'content' => base64_encode("Date;Odometer;Fuel;Price\n{$this->day(-5)};11000;10;20\n")]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->entityManager()->getRepository(Refueling::class)->count([]));
    }

    public function testItIsForTheOwnerOnly(): void
    {
        $bike = $this->addBike('rider', null);
        foreach (['export/refuelings', 'export/services', 'import'] as $page) {
            $this->browser('other-rider')->request('GET', '/dashboard/bike/'.$bike->getId().'/'.$page);
            self::assertResponseStatusCodeSame(403, $page);
        }
        $this->browser('other-rider')->request('POST', '/dashboard/bike/'.$bike->getId().'/import', ['content' => 'x']);
        self::assertResponseStatusCodeSame(403);
    }

    private function day(int $days): string
    {
        return (new \DateTimeImmutable('today '.$days.' days'))->format('j. n. Y');
    }

    private function send(KernelBrowser $client, Bike $bike, string $content): Crawler
    {
        $file = tempnam(sys_get_temp_dir(), 'bikelog-csv');
        file_put_contents($file, $content);
        try {
            $form = $client->request('GET', '/dashboard/bike/'.$bike->getId().'/import')->filter('#bike_import form')->form();
            $form['import_file[file]'] = new UploadedFile($file, 'entries.csv', 'text/csv', null, true);
            $page = $client->submit($form);
            self::assertLessThan(500, $client->getResponse()->getStatusCode(), $page->filter('title')->text(''));

            return $page;
        } finally {
            @unlink($file);
        }
    }

    /**
     * @return list<string> what the page says after it
     */
    private function confirm(KernelBrowser $client, Crawler $page): array
    {
        $client->submit($page->filter('input[name="content"]')->closest('form')->form());

        return $this->flashes($client);
    }
}
