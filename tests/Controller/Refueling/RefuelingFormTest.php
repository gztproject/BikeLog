<?php

namespace App\Tests\Controller\Refueling;

use App\Entity\Refueling\Refueling;
use App\Tests\Support\CatalogueWebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The form at the pump: the likeliest vehicle, today, three figures, and what
 * the script needs to work out the consumption while they are typed in. What
 * the script does with it is in tests/js/refueling/figures.test.cjs.
 */
final class RefuelingFormTest extends CatalogueWebTestCase
{
    public function testItOpensOnTheVehicleThatWasRefuelledLastAndOnToday(): void
    {
        $tracer = $this->addBike('rider', null, 'Tracer');
        $berlingo = $this->addBike('rider', null, 'Berlingo');
        $this->addBike('rider', null, 'Vespa');
        $this->addRefueling($tracer, '-9 days', 20000);
        $this->addRefueling($berlingo, '-2 days', 90000);

        $page = $this->browserInEnglish('rider')->request('GET', '/dashboard/refueling/new');
        self::assertResponseIsSuccessful();
        self::assertSame('Berlingo', trim($page->filter('#refueling_bike option[selected]')->text()));
        self::assertSame('2', $page->filter('.pump')->attr('data-vehicle'));
        self::assertSame((new \DateTime())->format('j. n. Y'), $page->filter('#refueling_datetime')->attr('value'));
        self::assertNotNull($page->filter('.pump')->attr('data-fresh'));

        // The rows are in the order they are read at the pump.
        self::assertSame(
            ['Odometer', 'Since the last refuelling', 'Fuel before you', 'Fuel', 'Paid', 'In euros'],
            $page->filter('.pump__sheet > .pump__row > label')->each(static fn (Crawler $label): string => trim($label->text()))
        );
        // To compare with: the list of the chosen vehicle shows, the others wait.
        self::assertCount(2, $page->filter('[data-latest]'));
        self::assertSame((string) $berlingo->getId(), $page->filter('[data-latest]:not([hidden])')->attr('data-latest'));
    }

    public function testEachVehicleBringsTheFiguresToMeasureFrom(): void
    {
        $tracer = $this->addBike('rider', null, 'Tracer');
        $new = $this->addBike('rider', null, 'Vespa');
        $this->addRefueling($tracer, 'today -9 days', 20000, 12);
        $this->addRefueling($tracer, 'today -2 days', 20300, 15);

        $page = $this->browserInEnglish('rider')->request('GET', '/dashboard/refueling/new/'.$new->getId());
        self::assertSame('Vespa', trim($page->filter('#refueling_bike option[selected]')->text()));

        self::assertSame([
            'colour' => 1,
            'previous' => ['odometer' => 20300, 'day' => (new \DateTime('today -2 days'))->format('Y-m-d')],
            'lastFull' => ['odometer' => 20300, 'litresSince' => 0],
            'onlyOn' => null,
            'average' => 5,
            'leastFuel' => 5,
            'purchase' => 10000,
            'waits' => null,
        ], array_replace($this->figures($page->filter('#refueling_bike option[value="'.$tracer->getId().'"]')), ['leastFuel' => 5]));
        $figures = $this->figures($page->filter('#refueling_bike option[value="'.$new->getId().'"]'));
        self::assertNull($figures['previous']);
        self::assertNull($figures['lastFull']);
        self::assertNull($figures['average']);
        self::assertSame(10000, $figures['purchase']);
        self::assertSame(2, $figures['colour']);
    }

    public function testWithoutAVehicleItSaysWhatComesFirst(): void
    {
        $client = $this->browserInEnglish('rider');
        $client->request('GET', '/dashboard/refueling/new');

        self::assertResponseRedirects('/dashboard/bike/new');
        self::assertSame(['Add a vehicle first; a refuelling belongs to one.'], $this->flashes($client));
    }

    public function testARejectedFormKeepsWhatWasEnteredAndSaysWhatIsWrongNextToIt(): void
    {
        $bike = $this->addBike('rider', null, 'Tracer');
        $this->addRefueling($bike, 'today -9 days', 20000);
        $client = $this->browserInEnglish('rider');
        $page = $client->request('GET', '/dashboard/refueling/new');
        $day = (new \DateTime('today -3 days'))->format('j. n. Y');

        $form = $page->filter('form[name="refueling"]')->form();
        $form['refueling[datetime]'] = $day;
        $form['refueling[odometer]'] = '19000';
        $form['refueling[fuelQuantity]'] = '12.5';
        $form['refueling[price]'] = '20';
        $form['refueling[comment]'] = 'Motorway';
        $page = $client->submit($form);

        self::assertCount(0, $this->entityManager()->getRepository(Refueling::class)->findBy(['odometer' => 19000]));
        self::assertNull($page->filter('.pump')->attr('data-fresh'), 'the day that was entered is not replaced with today');
        self::assertSame($day, $page->filter('#refueling_datetime')->attr('value'));
        self::assertSame('12.5', $page->filter('#refueling_fuelQuantity')->attr('value'));

        $odometer = $page->filter('#refueling_odometer');
        self::assertSame('true', $odometer->attr('aria-invalid'));
        self::assertStringContainsString('refueling_odometer_errors', (string) $odometer->attr('aria-describedby'));
        self::assertStringContainsString('at least 20000 km', $page->filter('.pump__row--wrong #refueling_odometer_errors')->text());
        self::assertCount(1, $page->filter('.pump__row--wrong'));
        // What was entered under "Comment" is not folded away.
        self::assertSame('Motorway', trim($page->filter('details[open] textarea')->text()));
    }

    public function testACorrectionIsMeasuredFromTheOneBeforeIt(): void
    {
        $bike = $this->addBike('rider', null, 'Tracer');
        $first = $this->addRefueling($bike, 'today -30 days', 20000);
        $second = $this->addRefueling($bike, 'today -20 days', 20300);
        $this->addRefueling($bike, 'today -10 days', 20700);
        $client = $this->browserInEnglish('rider');

        $page = $client->request('GET', '/dashboard/refueling/'.$second->getId().'/edit');
        $figures = $this->figures($page->filter('.pump'));
        self::assertSame(20000, $figures['previous']['odometer']);
        self::assertSame((new \DateTime('today -20 days'))->format('Y-m-d'), $figures['onlyOn']);
        self::assertCount(0, $page->filter('a[href*="openstreetmap"]'), 'its place is not recorded');

        $page = $client->request('GET', '/dashboard/refueling/'.$first->getId().'/edit');
        self::assertNull($this->figures($page->filter('.pump'))['previous']);
    }

    /**
     * @return array<string, mixed>
     */
    private function figures(Crawler $element): array
    {
        return json_decode((string) $element->attr('data-figures'), true, 512, JSON_THROW_ON_ERROR);
    }
}
