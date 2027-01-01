<?php

namespace App\Tests\Controller\Refueling;

use App\Entity\Bike\Bike;
use App\Entity\Refueling\Refueling;
use App\Notification\OverviewBuilder;
use App\Tests\Support\CatalogueWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Refuelling abroad: what was paid is saved at once in its own currency, and
 * its euros are entered when the rider knows them.
 */
final class CurrencyTest extends CatalogueWebTestCase
{
    private Bike $bike;
    private KernelBrowser $rider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bike = $this->addBike('rider', null, 'Tracer');
        $this->addRefueling($this->bike, 'today -9 days', 20000);
        $this->rider = $this->browserInEnglish('rider');
    }

    public function testItCountsAtOnceForEverythingButTheCosts(): void
    {
        $this->refuel(20200, '10', '6201', 'HUF');
        self::assertResponseRedirects();

        $saved = $this->saved(20200);
        self::assertNull($saved->getPrice());
        self::assertSame(6201.0, $saved->getPaidAmount());
        self::assertSame('HUF', $saved->getPaidCurrency());
        self::assertSame(5.0, $saved->getConsumption());

        $page = $this->rider->request('GET', '/dashboard/refueling?bike='.$this->bike->getId());
        $line = $page->filter('.fuel-log__entry')->first();
        self::assertSame("6,201\u{00A0}HUF", $line->filter('.fuel-log__price')->text());
        self::assertSame("620.1\u{00A0}HUF", $line->filter('.fuel-log__per-litre')->text());

        // Every sum that leaves it out says so.
        $note = 'without 1 refuelling in HUF';
        self::assertStringContainsString("0.00\u{00A0}€ ".$note, $page->filter('.fuel-log__month')->first()->text());
        foreach (['/dashboard/bike', '/dashboard/bike/'.$this->bike->getId(), '/dashboard/bike/'.$this->bike->getId().'/details'] as $url) {
            $page = $this->rider->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString("\u{00A0}€ ".$note, $page->filter('#main')->text(), $url);
        }

        $page = $this->rider->request('GET', '/dashboard');
        self::assertStringContainsString("6,201\u{00A0}HUF", $page->filter('.ledger .log-line')->first()->text());
        self::assertStringContainsString('1 refuelling without euros', $page->filter('.leads--waiting')->text());
    }

    public function testItsEurosAreEnteredLater(): void
    {
        $this->refuel(20200, '10', '6201', 'HUF');
        $page = $this->rider->request('GET', '/dashboard/waiting');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('.waiting'));
        self::assertEmpty($page->filter('.waiting__form input[inputmode]')->attr('value'), 'nothing to suggest from yet');

        $page = $this->rider->submit($page->filter('.waiting__form')->form(), [$page->filter('.waiting__form input[inputmode]')->attr('name') => '-3']);
        self::assertStringContainsString('cannot be negative', $page->filter('.waiting__form .form-error-list')->text());
        self::assertSame('-3.00', $page->filter('.waiting__form input[inputmode]')->attr('value'));
        self::assertNull($this->saved(20200)->getPrice());

        $this->rider->submit($page->filter('.waiting__form')->form(), [$page->filter('.waiting__form input[inputmode]')->attr('name') => '15,50']);
        self::assertResponseRedirects('/dashboard');
        $saved = $this->saved(20200);
        self::assertSame(15.5, $saved->getPrice());
        self::assertSame(6201.0, $saved->getPaidAmount());

        $page = $this->rider->request('GET', '/dashboard/refueling?bike='.$this->bike->getId());
        self::assertSame("15.50\u{00A0}€6,201\u{00A0}HUF", $page->filter('.fuel-log__price')->first()->text());
        self::assertStringNotContainsString('without', $page->filter('.fuel-log__month')->first()->text());
        self::assertCount(0, $this->rider->request('GET', '/dashboard')->filter('.leads--waiting'));
    }

    public function testTheLastRateIsSuggestedForTheNextOneInTheSameCurrency(): void
    {
        $this->refuel(20200, '10', '6000', 'HUF', '15');
        $this->refuel(20400, '10', '8000', 'HUF');
        $this->refuel(20600, '10', '20', 'CHF');

        $page = $this->rider->request('GET', '/dashboard/waiting');
        self::assertSame(['20.00', ''], $page->filter('.waiting__form input[inputmode]')->each(static fn (Crawler $field): string => (string) $field->attr('value')));
        self::assertStringContainsString('your last refuelling in HUF', $page->filter('.waiting')->first()->text());

        $page = $this->rider->request('GET', '/dashboard/refueling/new');
        $rates = json_decode((string) $page->filter('.pump')->attr('data-rates'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['HUF'], array_keys($rates));
        self::assertEqualsWithDelta(0.0025, $rates['HUF']['rate'], 0.0000001);
    }

    public function testTheFormStaysInTheCurrencyForATripAndThenReturnsToEuros(): void
    {
        $chosen = fn (): string => $this->rider->request('GET', '/dashboard/refueling/new')->filter('#refueling_currency option[selected]')->attr('value');
        self::assertSame('EUR', $chosen());

        $this->refuel(20200, '10', '6201', 'HUF');
        self::assertSame('HUF', $chosen());

        $this->entityManager()->getConnection()->executeStatement('UPDATE refueling SET created_on = ? WHERE odometer = 20200', [(new \DateTime('-8 days'))->format('Y-m-d H:i:s')]);
        self::assertSame('EUR', $chosen());
    }

    public function testCurrenciesThatWereUsedComeFirstAndTheOthersFollowByTheAlphabet(): void
    {
        $offered = fn (string $url = '/dashboard/refueling/new'): array => $this->rider->request('GET', $url)->filter('#refueling_currency option')->each(static fn (Crawler $option): string => $option->attr('value'));
        $others = static fn (string ...$used): array => array_values(array_diff(['ALL', 'AUD', 'BAM', 'BGN', 'CAD', 'CHF', 'CZK', 'DKK', 'EUR', 'GBP', 'GEL', 'HRK', 'HUF', 'ISK', 'MAD', 'MDL', 'MKD', 'NOK', 'NZD', 'PLN', 'RON', 'RSD', 'SEK', 'TND', 'TRY', 'UAH', 'USD'], $used));
        self::assertSame(['EUR', ...$others('EUR')], $offered());

        $this->refuel(20200, '10', '6201', 'HUF');
        $this->refuel(20400, '10', '20', 'CHF');
        $this->entityManager()->getConnection()->executeStatement('UPDATE refueling SET created_on = ?, datetime = ? WHERE odometer > 20000', [(new \DateTime())->format('Y-m-d H:i:s'), (new \DateTime('today'))->format('Y-m-d H:i:s')]);
        self::assertSame(['CHF', 'HUF', 'EUR', ...$others('CHF', 'HUF', 'EUR')], $offered(), 'sent from the phone at once, in the same second');
        self::assertSame('CHF', $this->rider->getCrawler()->filter('#refueling_currency option[selected]')->attr('value'));

        // It is about the day of the refuelling, not about when it was entered.
        $this->entityManager()->getConnection()->executeStatement('UPDATE refueling SET datetime = ? WHERE odometer = 20400', [(new \DateTime('-20 days'))->format('Y-m-d H:i:s')]);
        $order = ['HUF', 'EUR', 'CHF', ...$others('CHF', 'HUF', 'EUR')];
        self::assertSame($order, $offered());
        self::assertSame($order, $offered('/dashboard/refueling/'.$this->saved(20200)->getId().'/edit'));

        $this->addBike('other-rider', null);
        $this->rider = $this->browserInEnglish('other-rider');
        self::assertSame($others(), $offered(), 'what somebody else paid with does not count');
    }

    public function testSomebodyFilledBeforeTheRiderAbroad(): void
    {
        $this->refuel(20200, '20', '12000', 'HUF', '30', '5');

        $saved = $this->saved(20200);
        self::assertSame(15.0, $saved->getFuelQuantity());
        self::assertSame(9000.0, $saved->getPaidAmount());
        self::assertSame(22.5, $saved->getPrice());
    }

    public function testACorrectionCanChangeWhatItWasPaidIn(): void
    {
        $this->refuel(20200, '10', '6201', 'HUF', '15.5');
        $url = '/dashboard/refueling/'.$this->saved(20200)->getId().'/edit';

        $form = $this->rider->request('GET', $url)->filter('form[name="refueling"]')->form();
        self::assertSame('HUF', $form['refueling[currency]']->getValue());
        self::assertSame('6201.00', $form['refueling[price]']->getValue());
        self::assertSame('15.50', $form['refueling[euros]']->getValue());
        $form['refueling[euros]'] = '';
        $this->rider->submit($form);
        self::assertNull($this->saved(20200)->getPrice());

        $form = $this->rider->request('GET', $url)->filter('form[name="refueling"]')->form();
        $form['refueling[currency]'] = 'EUR';
        $form['refueling[price]'] = '16';
        $form['refueling[euros]'] = '99';
        $this->rider->submit($form);
        $saved = $this->saved(20200);
        self::assertSame(16.0, $saved->getPrice());
        self::assertTrue($saved->isPaidInEuros());
        self::assertSame(16.0, $saved->getPaidAmount());
    }

    public function testAnotherRiderCannotEnterTheEuros(): void
    {
        $this->refuel(20200, '10', '6201', 'HUF');
        $id = $this->saved(20200)->getId();

        $other = $this->browserInEnglish('other-rider');
        self::assertCount(0, $other->request('GET', '/dashboard/waiting')->filter('.waiting'));
        $other->request('POST', '/dashboard/refueling/'.$id.'/euros');
        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->saved(20200)->getPrice());
    }

    public function testTheOverviewByEmailSaysWhatIsLeftOut(): void
    {
        $this->refuel(20200, '10', '6201', 'HUF');
        $this->entityManager()->clear();

        $first = new \DateTimeImmutable('first day of this month midnight');
        $overview = (new OverviewBuilder())->build($this->user('rider'), $first->modify('-2 months'), $first->modify('+1 month'), $first->modify('-3 months'));
        self::assertSame(['HUF' => 1], $overview->total->withoutEuros);
        self::assertSame(20.0, $overview->total->fuelCost);

        $twig = static::getContainer()->get('twig');
        static::getContainer()->get('translator')->setLocale('en');
        foreach (['html', 'txt'] as $format) {
            self::assertStringContainsString('without 1 refuelling in HUF', $twig->render('mail/_figures.'.$format.'.twig', ['figures' => $overview->total, 'heading' => 'All']));
        }
    }

    private function refuel(int $odometer, string $litres, string $paid, string $currency, string $euros = '', string $before = ''): void
    {
        $form = $this->rider->request('GET', '/dashboard/refueling/new/'.$this->bike->getId())->filter('form[name="refueling"]')->form();
        $form['refueling[odometer]'] = (string) $odometer;
        $form['refueling[pumpStart]'] = $before;
        $form['refueling[fuelQuantity]'] = $litres;
        $form['refueling[price]'] = $paid;
        $form['refueling[currency]'] = $currency;
        $form['refueling[euros]'] = $euros;
        $this->rider->submit($form);
        self::assertResponseRedirects();
    }

    private function saved(int $odometer): Refueling
    {
        $this->entityManager()->clear();

        return $this->entityManager()->getRepository(Refueling::class)->findOneBy(['odometer' => $odometer]);
    }
}
