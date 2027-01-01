<?php

namespace App\Tests\Controller\Maintenance;

use App\Entity\Bike\Bike;
use App\Entity\Maintenance\Maintenance;
use App\Entity\Workshop\CreateWorkshopCommand;
use App\Tests\Support\CatalogueWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A service is often written down afterwards, with its own day and the reading
 * of that day.
 *
 * The vehicle was bought two months ago at 10,000 km. It was refuelled 30, 20
 * and 10 days ago at 10,200, 10,500 and 10,900 km.
 */
final class PastServiceTest extends CatalogueWebTestCase
{
    private string $bike;
    private KernelBrowser $rider;

    protected function setUp(): void
    {
        $this->enforceForeignKeys();
        parent::setUp();

        $bike = $this->addBike('rider', null, 'Tracer');
        $this->bike = (string) $bike->getId();
        $owner = $bike->getOwner();
        $garage = new CreateWorkshopCommand();
        $garage->name = 'Home garage';
        $garage = $owner->createWorkshop($garage);
        $garage->addClient($owner, $owner);
        $this->save($garage);
        foreach (['today -30 days' => 10200, 'today -20 days' => 10500, 'today -10 days' => 10900] as $day => $odometer) {
            $this->addRefueling($bike, $day, $odometer);
        }
        $this->rider = $this->browserInEnglish('rider');
    }

    /**
     * @dataProvider waysToTypeADay
     */
    public function testTheDayIsReadHoweverItIsTyped(string $format): void
    {
        $this->record((new \DateTime('today -25 days'))->format($format), 10300);

        self::assertTrue($this->rider->getResponse()->isRedirect());
        self::assertSame($this->day('today -25 days'), $this->service()->getDate()->format('j. n. Y'));
    }

    public function waysToTypeADay(): iterable
    {
        yield 'without spaces, with zeros' => ['d.m.Y'];
        yield 'without spaces' => ['j.n.Y'];
        yield 'as the pages show it' => ['j. n. Y'];
        yield 'with two digits for the year' => ['j. n. y'];
    }

    /**
     * @dataProvider fittingReadings
     */
    public function testAReadingThatFitsItsDayIsSaved(string $day, int $odometer): void
    {
        $this->record($this->day($day), $odometer);

        self::assertTrue($this->rider->getResponse()->isRedirect());
        self::assertSame($odometer, $this->service()->getOdometer());
        self::assertSame(10900, $this->reload(Bike::class, $this->bike)->getOdometer(), 'the vehicle has not gone back');
    }

    public function fittingReadings(): iterable
    {
        yield 'between two refuellings' => ['today -25 days', 10300];
        yield 'before the refuelling of that day' => ['today -20 days', 10450];
        yield 'after the refuelling of that day' => ['today -20 days', 10600];
        yield 'before the latest refuelling, on its day' => ['today -10 days', 10850];
    }

    /**
     * @dataProvider readingsOutOfPlace
     */
    public function testAReadingThatDoesNotFitBetweenTheOthersIsRefusedAndSaysWhichOne(string $day, int $odometer, string $message): void
    {
        $page = $this->record($this->day($day), $odometer);

        self::assertFalse($this->rider->getResponse()->isRedirect());
        self::assertSame([$message], $this->errors($page));
        self::assertSame([], $this->entityManager()->getRepository(Maintenance::class)->findAll());
    }

    public function readingsOutOfPlace(): iterable
    {
        yield 'today' => ['today', 10800, 'Odometer must be at least 10900 km, the reading recorded on '.$this->day('today -10 days').'.'];
        yield 'above a later one' => ['today -25 days', 10600, 'Odometer can be at most 10500 km, the reading recorded on '.$this->day('today -20 days').'.'];
        yield 'below an earlier one' => ['today -15 days', 10400, 'Odometer must be at least 10500 km, the reading recorded on '.$this->day('today -20 days').'.'];
        yield 'below the purchase' => ['today -40 days', 9000, 'Odometer must be at least 10000 km, the reading at purchase.'];
    }

    /**
     * The form starts with today, and 10,300 km is too low for today. That is
     * not what is wrong here.
     */
    public function testADayThatIsNotUnderstoodIsTheOnlyThingPointedOut(): void
    {
        $page = $this->record('sometime in May', 10300);

        self::assertSame(['Enter the date as day. month. year, for example 31. 12. 2026.'], $this->errors($page));
        self::assertSame('sometime in May', $page->filter('#maintenance_date')->attr('value'));

        $this->record($this->day('today -25 days'), 10300);
        $page = $this->send($this->rider->request('GET', '/dashboard/maintenance/'.$this->service()->getId().'/edit'), '31. 2. 2026', 12000);
        self::assertCount(1, $this->errors($page), 'the same when correcting');
    }

    public function testARefuellingIsNotJudgedByTheWrongDayEither(): void
    {
        $form = $this->rider->request('GET', '/dashboard/refueling/new/'.$this->bike)->filter('form[name="refueling"]')->form();
        $form['refueling[datetime]'] = '31. 2. 2026';
        $form['refueling[odometer]'] = '10300';
        $form['refueling[fuelQuantity]'] = '5';
        $form['refueling[price]'] = '8';

        self::assertSame(['Enter the date as day. month. year, for example 31. 12. 2026.'], $this->errors($this->rider->submit($form), ''));
    }

    private function record(string $day, int $odometer): Crawler
    {
        return $this->send($this->rider->request('GET', '/dashboard/maintenance/new/'.$this->bike), $day, $odometer);
    }

    private function send(Crawler $page, string $day, int $odometer): Crawler
    {
        self::assertResponseIsSuccessful();
        $form = $page->filter('form[name="maintenance"]')->form();
        $form['maintenance[date]'] = $day;
        $form['maintenance[odometer]'] = (string) $odometer;

        return $this->rider->submit($form);
    }

    /**
     * @return list<string>
     */
    private function errors(Crawler $page, string $field = '.field--wrong '): array
    {
        return $page->filter($field.'.form-error-list')->each(static fn (Crawler $error): string => trim($error->text()));
    }

    private function day(string $day): string
    {
        return (new \DateTime($day))->format('j. n. Y');
    }

    private function service(): Maintenance
    {
        $this->entityManager()->clear();
        $services = $this->entityManager()->getRepository(Maintenance::class)->findAll();
        self::assertCount(1, $services);

        return $services[0];
    }
}
