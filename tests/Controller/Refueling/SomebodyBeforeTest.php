<?php

namespace App\Tests\Controller\Refueling;

use App\Entity\Refueling\Refueling;
use App\Tests\Support\CatalogueWebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Somebody else filled first and the pump went on counting: the rider enters
 * what it showed then and what it shows now, and only the difference is saved.
 */
final class SomebodyBeforeTest extends CatalogueWebTestCase
{
    public function testOnlyTheOwnShareIsSavedAndMeasured(): void
    {
        $bike = $this->addBike('rider', null, 'Tracer');
        $this->addRefueling($bike, 'today -9 days', 20000);

        $this->send($bike, '11,42', '20,05', '31,06', 20200);

        self::assertResponseRedirects();
        $saved = $this->entityManager()->getRepository(Refueling::class)->findOneBy(['odometer' => 20200]);
        self::assertSame(8.63, $saved->getFuelQuantity());
        self::assertSame(13.37, $saved->getPrice());
        self::assertEqualsWithDelta(4.315, $saved->getConsumption(), 0.0001);
    }

    public function testLeftEmptyEverythingIsTheirOwn(): void
    {
        $bike = $this->addBike('rider', null, 'Tracer');

        $this->send($bike, '', '20.05', '31.06', 20200);

        self::assertResponseRedirects();
        $saved = $this->entityManager()->getRepository(Refueling::class)->findOneBy(['odometer' => 20200]);
        self::assertSame(20.05, $saved->getFuelQuantity());
        self::assertSame(31.06, $saved->getPrice());
    }

    /**
     * @dataProvider wrongStarts
     */
    public function testAReadingThatCannotBeRightIsSentBackAsItWasEntered(string $before, string $message): void
    {
        $bike = $this->addBike('rider', null, 'Tracer');

        $page = $this->send($bike, $before, '20.05', '31.06', 20200);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $this->entityManager()->getRepository(Refueling::class)->findAll());
        self::assertStringContainsString($message, $page->filter('.pump__row--wrong:not([hidden]) #refueling_pumpStart_errors')->text());
        self::assertCount(1, $page->filter('.pump__row--wrong'));
        self::assertSame($before, $page->filter('#refueling_pumpStart')->attr('value'));
        self::assertSame('20.05', $page->filter('#refueling_fuelQuantity')->attr('value'));
        self::assertNotNull($page->filter('#refueling-somebody-before')->attr('checked'));
    }

    public function wrongStarts(): iterable
    {
        yield 'more than at the end' => ['20.06', 'less than the total fuel'];
        yield 'as much as at the end' => ['20.05', 'less than the total fuel'];
        yield 'below zero' => ['-1', 'cannot be negative'];
    }

    public function testItIsAskedForOnlyWhenSomebodyWasThere(): void
    {
        $bike = $this->addBike('rider', null, 'Tracer');
        $refueling = $this->addRefueling($bike, 'today -9 days', 20000);
        $rider = $this->browserInEnglish('rider');

        $page = $rider->request('GET', '/dashboard/refueling/new');
        self::assertCount(1, $page->filter('.pump__row[hidden] #refueling_pumpStart'));
        self::assertNull($page->filter('#refueling-somebody-before')->attr('checked'));
        // The box itself is not sent.
        self::assertNull($page->filter('#refueling-somebody-before')->attr('name'));

        // What is corrected is the share itself.
        $page = $rider->request('GET', '/dashboard/refueling/'.$refueling->getId().'/edit');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('#refueling_pumpStart, #refueling-somebody-before'));
    }

    private function send(object $bike, string $before, string $litres, string $paid, int $odometer): Crawler
    {
        $rider = $this->browserInEnglish('rider');
        $form = $rider->request('GET', '/dashboard/refueling/new/'.$bike->getId())->filter('form[name="refueling"]')->form();
        $form['refueling[odometer]'] = (string) $odometer;
        $form['refueling[pumpStart]'] = $before;
        $form['refueling[fuelQuantity]'] = $litres;
        $form['refueling[price]'] = $paid;

        return $rider->submit($form);
    }
}
