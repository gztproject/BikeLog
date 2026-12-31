<?php

namespace App\Tests\Controller\Bike;

use App\Entity\Bike\Bike;
use App\Tests\Support\CatalogueWebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A vehicle has five short pages under one cover in its colour, and the last
 * entries of all vehicles are on Home.
 */
class VehiclePagesTest extends CatalogueWebTestCase
{
    private const PAGES = ['Overview' => '', 'Fuel' => '/fuel', 'Services' => '/services', 'Plan' => '/service-plan', 'Details' => '/details'];

    public function testTheFivePagesShareACoverAndLeadToEachOther(): void
    {
        $this->addBike('rider', null, 'Tracer');
        $bike = $this->addBike('rider', null, 'Berlingo');
        $this->addRefueling($bike, 'today -9 days', 20000);
        $rider = $this->browserInEnglish('rider');
        $base = '/dashboard/bike/'.$bike->getId();

        foreach (self::PAGES as $name => $page) {
            $crawler = $rider->request('GET', $base.$page);
            self::assertResponseIsSuccessful($name);
            self::assertSame('Berlingo', $crawler->filter('h1')->text());
            self::assertSame('20,000 km', $crawler->filter('.cover__odometer')->text());
            self::assertSame((string) $bike->getColour(), $crawler->filter('.vehicle')->attr('data-vehicle'));

            $tabs = $crawler->filter('.cover__tab');
            self::assertSame(array_keys(self::PAGES), $tabs->each(static fn (Crawler $tab): string => $tab->text()));
            self::assertSame(array_map(static fn (string $end): string => $base.$end, array_values(self::PAGES)), $tabs->each(static fn (Crawler $tab): string => (string) $tab->attr('href')));
            self::assertSame([$name], $crawler->filter('.cover__tab[aria-current="page"]')->each(static fn (Crawler $tab): string => $tab->text()));
        }
    }

    public function testToAnyoneElseNoneOfThePagesOpens(): void
    {
        $bike = $this->addBike('rider', null, 'Tracer');
        foreach (self::PAGES as $name => $page) {
            $other = $this->browserInEnglish('other-rider');
            $text = $other->request('GET', '/dashboard/bike/'.$bike->getId().$page)->text();
            self::assertContains($other->getResponse()->getStatusCode(), [403, 404], $name);
            self::assertStringNotContainsString('Tracer', $text, $name);

            $anonymous = $this->browser(null);
            $anonymous->request('GET', '/dashboard/bike/'.$bike->getId().$page);
            self::assertStringContainsString('/login', (string) $anonymous->getResponse()->headers->get('Location'), $name);
        }
    }

    public function testTheServicesAreGroupedByYearWithWhatTheWholeYearCost(): void
    {
        $bike = $this->addBike('rider', null, 'Tracer');
        $oil = $this->addTask('Oil change');
        // More than one page of them in a single year: the total still counts all.
        foreach (range(1, 21) as $number) {
            $this->addService($bike, sprintf('2025-03-%02d', $number), 10000 + $number, [$oil]);
        }
        $this->addService($bike, '2026-01-05', 11000, [$oil]);
        $this->addService($this->addBike('rider', null, 'Vespa'), '2025-05-05', 12000, [$oil]);
        $rider = $this->browserInEnglish('rider');

        $years = static fn (Crawler $page): array => $page->filter('.service-log__year')->each(static fn (Crawler $year): string => preg_replace('/\s+/u', ' ', $year->text()));
        $page = $rider->request('GET', '/dashboard/bike/'.$bike->getId().'/services');
        self::assertSame(['2026 1 service, 10.00 €', '2025 21 services, 210.00 €'], $years($page));
        self::assertCount(20, $page->filter('.service-log__entry'));
        self::assertSame(['2025 21 services, 210.00 €'], $years($rider->request('GET', '/dashboard/bike/'.$bike->getId().'/services?page=2')));
        // The history has the services of all vehicles.
        self::assertSame(['2026 1 service, 10.00 €', '2025 22 services, 220.00 €'], $years($rider->request('GET', '/dashboard/maintenance')));
    }

    public function testHomeShowsTheLatestEntriesOfAllVehicles(): void
    {
        $tracer = $this->addBike('rider', null, 'Tracer');
        $vespa = $this->addBike('rider', null, 'Vespa');
        foreach ([20, 19, 18, 17] as $place => $days) {
            $this->addRefueling($tracer, 'today -'.$days.' days', 20000 + 300 * $place);
        }
        $this->addService($vespa, 'today -2 days', 12000, [$this->addTask('Oil change')]);
        $this->addRefueling($vespa, 'today -1 day', 12050);
        $this->addRefueling($this->addBike('other-rider', null, 'Secret'), 'today', 30000);

        $lines = $this->browserInEnglish('rider')->request('GET', '/dashboard')->filter('.log-line');
        self::assertSame(
            ['Refuelling, Vespa', 'Service, Vespa', 'Refuelling, Tracer', 'Refuelling, Tracer', 'Refuelling, Tracer'],
            $lines->each(static fn (Crawler $line): string => $line->filter('.log-line__open')->text())
        );
        self::assertSame('Oil change', $lines->eq(1)->filter('.log-line__what')->text());
        self::assertStringStartsWith('/dashboard/maintenance/', (string) $lines->eq(1)->filter('.log-line__open')->attr('href'));
        self::assertStringEndsWith('/edit', (string) $lines->eq(0)->filter('.log-line__open')->attr('href'));
    }

    public function testANewVehicleStartsWithAColourThatIsFreeAndAnotherCanBeChosen(): void
    {
        $this->addBike('rider', null, 'Tracer');
        $this->addBike('rider', null, 'Berlingo');
        $rider = $this->browserInEnglish('rider');

        $crawler = $rider->request('GET', '/dashboard/bike/new');
        self::assertSame(['Blue', 'Plum', 'Ochre', 'Dark green', 'Pink', 'Dark blue'], $crawler->filter('.colour-choice label')->each(static fn (Crawler $label): string => trim($label->text())));
        $form = $crawler->filter('form[name="bike"]')->form();
        self::assertSame('3', $form['bike[colour]']->getValue());

        $rider->submit($form, [
            'bike[nickname]' => 'Vespa',
            'bike[purchaseDate]' => '1. 3. 2020',
            'bike[purchasePrice]' => '5000',
            'bike[purchaseOdometer]' => '1200',
            'bike[year]' => '2012',
            'bike[fuelTanksize]' => '8',
            'bike[colour]' => '5',
        ]);
        self::assertTrue($rider->getResponse()->isRedirect(), (string) $rider->getResponse()->getStatusCode());
        $vespa = $this->entityManager()->getRepository(Bike::class)->findOneBy(['nickname' => 'Vespa']);
        self::assertSame(5, $vespa->getColour());
        self::assertSame('5', $this->browserInEnglish('rider')->request('GET', '/dashboard/bike/'.$vespa->getId())->filter('.vehicle')->attr('data-vehicle'));
    }

    public function testAColourThatDoesNotExistIsRefused(): void
    {
        $bike = $this->addBike('rider', null, 'Tracer');
        $rider = $this->browserInEnglish('rider');
        $values = $rider->request('GET', '/dashboard/bike/'.$bike->getId().'/edit')->filter('form[name="bike"]')->form()->getPhpValues();
        $values['bike']['colour'] = '7';
        $rider->request('POST', '/dashboard/bike/'.$bike->getId().'/edit', $values);

        self::assertFalse($rider->getResponse()->isRedirect());
        self::assertLessThan(500, $rider->getResponse()->getStatusCode());
        self::assertSame(1, $this->reload(Bike::class, $bike)->getColour());
    }
}
