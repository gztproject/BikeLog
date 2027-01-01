<?php

namespace App\Tests\Controller\PumpStop;

use App\Bike\VehicleRemover;
use App\Entity\Bike\Bike;
use App\Entity\PumpStop\PumpStop;
use App\Entity\PumpStop\PumpTurn;
use App\Entity\Refueling\Refueling;
use App\Tests\Support\CatalogueWebTestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * What was entered at a pump arrives from the form or from the phone that
 * kept it, becomes refuellings, and waits for the rider when it does not fit.
 */
final class PumpStopTest extends CatalogueWebTestCase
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

    public function testItBecomesARefuellingAndTheFormLearnsWhereToGo(): void
    {
        $stop = $this->stop(20200, 10, ['comment' => ' Trieste ', 'latitude' => 45.65, 'longitude' => 13.7768]);
        $answer = $this->send($stop, keep: false);

        self::assertResponseIsSuccessful();
        self::assertSame(['state' => 'recorded', 'url' => '/dashboard/refueling?bike='.$this->bike->getId()], $answer);
        $saved = $this->saved(20200);
        self::assertSame([10.0, 15.5, 5.0, 'Trieste', 45.65], [$saved->getFuelQuantity(), $saved->getPrice(), $saved->getConsumption(), $saved->getComment(), (float) $saved->getLatitude()]);
        self::assertSame(['Refuelling saved. This tank: 5 l/100 km.'], $this->messagesOn($answer['url']));
    }

    public function testOneThatIsSentTwiceIsThereOnce(): void
    {
        $stop = $this->stop(20200, 10);
        self::assertSame(['state' => 'recorded'], $this->send($stop));
        self::assertSame(['state' => 'recorded'], $this->send($stop));

        self::assertCount(2, $this->refuellings());
    }

    public function testTheFormGetsBackWhatDoesNotFitAndNothingIsKept(): void
    {
        $answer = $this->send($this->stop(19000, 10), keep: false);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('rejected', $answer['state']);
        self::assertSame([[0, 'odometer']], array_map(static fn (array $problem): array => [$problem['turn'], $problem['field']], $answer['problems']));
        self::assertStringContainsString('20000', $answer['problems'][0]['message']);
        self::assertSame(0, $this->howMany(PumpStop::class));
    }

    public function testOneFromThePhoneThatDoesNotFitWaitsAndIsCorrected(): void
    {
        $stop = $this->stop(19000, 10, ['day' => $this->day(-3)]);
        self::assertSame('waiting', $this->send($stop)['state']);
        self::assertSame('waiting', $this->send($stop)['state'], 'The answer got lost and it came again.');
        self::assertCount(1, $this->refuellings());

        $page = $this->rider->request('GET', '/dashboard');
        self::assertStringContainsString('1 refuelling to correct', $page->filter('.leads--waiting')->text());
        $page = $this->rider->request('GET', '/dashboard/waiting');
        self::assertCount(1, $page->filter('.waiting'));
        self::assertStringContainsString('20000', $page->filter('.waiting__why')->text());

        // One that was entered after it cannot be measured yet.
        self::assertSame('recorded', $this->send($this->stop(20500, 10))['state']);
        self::assertNull($this->saved(20500)->getConsumption());

        $page = $this->rider->request('GET', '/dashboard/refueling/waiting/'.$stop['id']);
        $sending = json_decode($page->filter('.pump')->attr('data-waiting'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(19000, $sending['stop']['odometer'] ?? $sending['stop']['turns'][0]['odometer']);
        self::assertSame('odometer', $sending['problems'][0]['field']);

        $sending['stop']['turns'][0]['odometer'] = 20200;
        self::assertSame('recorded', $this->send($sending['stop'], keep: false)['state']);
        self::assertSame(5.0, $this->saved(20200)->getConsumption());
        self::assertEqualsWithDelta(3.33, $this->saved(20500)->getConsumption(), 0.01, 'It follows on from the one that was missing.');
        self::assertCount(0, $this->rider->request('GET', '/dashboard/waiting')->filter('.waiting'));
    }

    public function testTheEarlierOneOfADayCanBeCorrectedLast(): void
    {
        $first = $this->stop(19000, 10, ['time' => '09:10']);
        self::assertSame('waiting', $this->send($first)['state']);
        self::assertSame('recorded', $this->send($this->stop(20500, 12, ['time' => '16:40']))['state']);

        $first['turns'][0]['odometer'] = 20200;
        self::assertSame('recorded', $this->send($first, keep: false)['state']);

        self::assertSame(5.0, $this->saved(20200)->getConsumption());
        self::assertSame(4.0, $this->saved(20500)->getConsumption());
        self::assertSame(20500, $this->reload(Bike::class, $this->bike)->getLastRefueling()->getOdometer());
    }

    public function testAtThePumpALowerOdometerOfTheSameDayIsASlip(): void
    {
        $this->send($this->stop(20500, 12));

        self::assertSame('rejected', $this->send($this->stop(20200, 10), keep: false)['state']);
    }

    public function testWhatIsMissingIsAskedFor(): void
    {
        $stop = $this->stop(20200, 10);
        $stop['paid'] = null;
        $stop['turns'][0]['odometer'] = null;
        $stop['turns'][0]['reading'] = 'ten';
        $answer = $this->send($stop);

        self::assertSame('waiting', $answer['state']);
        self::assertEqualsCanonicalizing([[0, 'reading'], [null, 'paid'], [0, 'odometer']], array_map(static fn (array $problem): array => [$problem['turn'], $problem['field']], $answer['problems']));
    }

    public function testAWrongReadingSaysNothingAboutThePrice(): void
    {
        $stop = $this->stop(20200, 10);
        array_unshift($stop['turns'], ['vehicle' => null, 'reading' => 12]);
        $answer = $this->send($stop, keep: false);

        self::assertSame([['turn' => 1, 'field' => 'reading', 'message' => 'The pump must show more here than after the vehicle before (12.00 l).']], $answer['problems']);
    }

    public function testTheSameRefuellingEnteredElsewhereIsNotRecordedAgain(): void
    {
        $this->addRefueling($this->bike, 'today', 20200);
        $answer = $this->send($this->stop(20200, 10));

        self::assertSame('waiting', $answer['state']);
        self::assertStringContainsString('recorded for this day already', $answer['problems'][0]['message']);

        $page = $this->rider->request('GET', '/dashboard/waiting');
        $this->rider->submit($page->filter('.waiting form')->form());
        self::assertResponseRedirects('/dashboard/waiting');
        self::assertSame(0, $this->howMany(PumpStop::class));
        self::assertSame(0, $this->howMany(PumpTurn::class));
        self::assertCount(2, $this->refuellings());
    }

    public function testAnotherCurrencyComesAlong(): void
    {
        $this->send($this->stop(20200, 10, ['paid' => 6201, 'currency' => 'HUF']));

        $saved = $this->saved(20200);
        self::assertSame([6201.0, 'HUF', null], [$saved->getPaidAmount(), $saved->getPaidCurrency(), $saved->getPrice()]);
    }

    public function testItIsOnlyTakenFromTheOneWhoEnteredIt(): void
    {
        $stop = $this->stop(19000, 10);
        $this->send($stop);
        $owner = (string) $this->user('rider')->getId();

        $other = $this->browserInEnglish('other-rider');
        self::assertSame('somebodyElse', $this->send($stop, browser: $other, user: $owner)['state']);
        self::assertSame('somebodyElse', $this->send($stop, browser: $other, user: (string) $this->user('other-rider')->getId())['state']);
        $other->request('GET', '/dashboard/refueling/waiting/'.$stop['id']);
        self::assertResponseStatusCodeSame(403);
        $other->request('POST', '/dashboard/pump-stops/'.$stop['id'].'/discard');
        self::assertResponseStatusCodeSame(403);
        self::assertSame(1, $this->howMany(PumpStop::class));

        // The vehicle of somebody else is no vehicle at all.
        $mine = $this->stop(20200, 10);
        self::assertSame('vehicle', $this->send($mine, browser: $other, user: (string) $this->user('other-rider')->getId())['problems'][0]['field']);
        self::assertCount(1, $this->refuellings());
    }

    public function testOnlyTheAppItselfCanSendIt(): void
    {
        $content = json_encode(['user' => (string) $this->user('rider')->getId(), 'stop' => $this->stop(20200, 10)]);
        $this->rider->request('POST', '/dashboard/pump-stops', [], [], ['CONTENT_TYPE' => 'text/plain'], $content);
        self::assertResponseStatusCodeSame(415);

        $nobody = $this->browser(null);
        $nobody->request('POST', '/dashboard/pump-stops', [], [], ['CONTENT_TYPE' => 'application/json'], $content);
        self::assertResponseRedirects();
        self::assertCount(1, $this->refuellings());
    }

    /**
     * @dataProvider unreadable
     */
    public function testWhatTheFormNeverSendsIsRefused(array $changes): void
    {
        $answer = $this->send(array_replace($this->stop(20200, 10), $changes));

        self::assertResponseStatusCodeSame(400);
        self::assertSame(['state' => 'unreadable'], $answer);
    }

    public function unreadable(): iterable
    {
        yield 'no id' => [['id' => 'one']];
        yield 'no day' => [['day' => '2026-02-31']];
        yield 'no vehicles' => [['turns' => []]];
        yield 'a queue of them' => [['turns' => array_fill(0, 9, ['reading' => 1])]];
        yield 'a vehicle that is none' => [['turns' => ['one']]];
    }

    public function testSeveralVehiclesAtOnePumpEachGetTheirPart(): void
    {
        $second = $this->addBike('rider', null, 'Virago');
        $answer = $this->send($this->joint($second), keep: false);

        // Somebody else was there, who can get a part as well.
        self::assertSame(['state' => 'recorded', 'url' => '/dashboard/refueling/'.$this->saved(20200)->getId().'/share'], $answer);
        self::assertSame([11.42, 17.69], [$this->saved(20200)->getFuelQuantity(), $this->saved(20200)->getPrice()]);
        self::assertSame([8.63, 13.36, 'Virago'], [$this->saved(11000)->getFuelQuantity(), $this->saved(11000)->getPrice(), $this->saved(11000)->getBike()->getName()]);
        self::assertCount(3, $this->refuellings(), 'The one of somebody else is not recorded.');
        self::assertSame(['2 refuellings saved.'], $this->messagesOn($answer['url']));
    }

    public function testThePageWithTheCodesIsForTheOthersWhoWereThere(): void
    {
        $second = $this->addBike('rider', null, 'Virago');
        $stop = $this->joint($second);
        $this->send($stop);
        $url = '/dashboard/refueling/'.$this->saved(11000)->getId();

        $page = $this->rider->click($this->rider->request('GET', $url.'/edit')->selectLink('Show the codes')->link());
        self::assertResponseIsSuccessful();
        $codes = $page->filter('[data-codes]');
        self::assertSame('/dashboard/refueling/new', $codes->attr('data-address'));
        self::assertSame(['Maja', 25], [json_decode($codes->attr('data-stop'), true)['turns'][2]['name'], json_decode($codes->attr('data-stop'), true)['turns'][2]['reading']]);

        $this->browserInEnglish('other-rider')->request('GET', $url.'/share');
        self::assertResponseStatusCodeSame(403);
    }

    public function testWithNobodyElseThereAreNoCodes(): void
    {
        $second = $this->addBike('rider', null, 'Virago');
        $stop = $this->joint($second);
        array_pop($stop['turns']);
        self::assertSame('/dashboard/refueling', $this->send($stop, keep: false)['url']);

        $url = '/dashboard/refueling/'.$this->saved(11000)->getId();
        self::assertCount(0, $this->rider->request('GET', $url.'/edit')->selectLink('Show the codes'));
        $this->rider->request('GET', $url.'/share');
        self::assertResponseRedirects($url.'/edit');
    }

    public function testSomebodyBeforeIsNotOneToShareWithAtOnce(): void
    {
        $stop = $this->stop(20200, 1);
        $own = ['reading' => 20.0] + $stop['turns'][0];
        $stop['turns'] = [['vehicle' => null, 'name' => '', 'odometer' => null, 'reading' => 8.5], $own];

        self::assertStringStartsWith('/dashboard/refueling?bike=', $this->send($stop, keep: false)['url']);
        self::assertCount(1, $this->rider->request('GET', '/dashboard/refueling/'.$this->saved(20200)->getId().'/edit')->selectLink('Show the codes'));
    }

    /**
     * What the form asks when it was opened with a code.
     */
    public function testACodeThatWasReadBeforeIsKnown(): void
    {
        $this->enforceForeignKeys();
        $this->rider = $this->browserInEnglish('rider');
        $stop = $this->stop(20200, 1);
        $ask = function (?KernelBrowser $browser = null) use (&$stop): array {
            ($browser ?? $this->rider)->request('GET', '/dashboard/pump-stops/'.$stop['id']);
            self::assertResponseIsSuccessful();

            return json_decode((string) ($browser ?? $this->rider)->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        };

        self::assertSame(['state' => 'unknown'], $ask());
        $this->send(['paid' => null] + $stop);
        self::assertSame(['state' => 'waiting', 'url' => '/dashboard/refueling/waiting/'.$stop['id']], $ask());
        $this->send($stop);
        $id = $this->saved(20200)->getId();
        self::assertSame(['state' => 'recorded', 'url' => '/dashboard/refueling/'.$id.'/edit'], $ask());
        $page = $this->rider->request('GET', '/dashboard/refueling/'.$id.'/edit');
        $this->rider->submit($page->filter('form[action$="/delete"]')->form());
        self::assertCount(1, $this->refuellings());
        self::assertSame(['state' => 'gone'], $ask());

        $stop = $this->stop(20300, 1);
        $this->send($stop);
        self::assertSame(['state' => 'gone'], $ask($this->browserInEnglish('other-rider')), 'Nobody learns what somebody else has.');
    }

    public function testAPartThatIsSavedLaterCanBeTheEarlierOfTwoOnItsDay(): void
    {
        $this->send(['time' => '16:00'] + $this->stop(20400, 1));
        $earlier = ['time' => '09:00'] + $this->stop(20200, 1);

        self::assertSame('rejected', $this->send($earlier, keep: false)['state']);
        self::assertSame('recorded', $this->send($earlier, keep: false, late: true)['state']);
        self::assertNotNull($this->saved(20400)->getConsumption());
    }

    public function testAllOfThemAreRecordedOrNone(): void
    {
        $second = $this->addBike('rider', null, 'Virago');
        $stop = $this->joint($second);
        $stop['turns'][1]['odometer'] = 9000;
        $answer = $this->send($stop, keep: false);
        self::assertSame([[1, 'odometer']], array_map(static fn (array $problem): array => [$problem['turn'], $problem['field']], $answer['problems']));

        $stop['turns'][1] = ['odometer' => 20300] + $stop['turns'][0];
        $stop['turns'][1]['reading'] = 20.05;
        self::assertSame('vehicle', $this->send($stop, keep: false)['problems'][0]['field'], 'A vehicle is filled once.');
        self::assertCount(1, $this->refuellings());
    }

    public function testAWrongReadingIsCorrectedForAllOfThemAtOnce(): void
    {
        $second = $this->addBike('rider', null, 'Virago');
        $this->send($this->joint($second));
        $id = $this->saved(20200)->getId();

        $page = $this->rider->request('GET', '/dashboard/refueling/'.$id.'/edit');
        self::assertStringContainsString("Joint refuelling: Tracer, Virago, Maja.", $page->filter('.alert-info:not(.js-outbox)')->text());
        $page = $this->rider->click($page->selectLink('Correct together')->link());
        $sent = json_decode($page->filter('.pump')->attr('data-waiting'), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($sent['corrects']);
        self::assertCount(2, $sent['figures']);

        $sent['stop']['turns'][0]['reading'] = 12.42;
        $answer = $this->send($sent['stop'], keep: false, corrects: true);
        self::assertSame('recorded', $answer['state']);
        self::assertSame([12.42, 19.24], [$this->saved(20200)->getFuelQuantity(), $this->saved(20200)->getPrice()]);
        self::assertSame([7.63, 11.81], [$this->saved(11000)->getFuelQuantity(), $this->saved(11000)->getPrice()]);
        self::assertTrue($this->saved(20200)->getId()->equals($id), 'They are the same refuellings as before.');

        // Left out and put in another order.
        $sent['stop']['turns'] = [['odometer' => 11010] + $sent['stop']['turns'][1], $sent['stop']['turns'][2]];
        self::assertSame('recorded', $this->send($sent['stop'], keep: false, corrects: true)['state']);
        self::assertCount(2, $this->refuellings());
        self::assertSame(20.05, $this->saved(11010)->getFuelQuantity());
        self::assertSame(20000, $this->reload(Bike::class, $this->bike)->getLastRefueling()->getOdometer());
    }

    public function testTwoThatChangePlacesStayTheSameRefuellings(): void
    {
        $second = $this->addBike('rider', null, 'Virago');
        $sent = $this->joint($second);
        $this->send($sent);
        $ids = [$this->saved(20200)->getId(), $this->saved(11000)->getId()];

        // The vehicles change places. What the pump showed after the first and after the second of them stays.
        $turns = $sent['turns'];
        $sent['turns'][0] = ['reading' => $turns[0]['reading']] + $turns[1];
        $sent['turns'][1] = ['reading' => $turns[1]['reading']] + $turns[0];
        self::assertSame('recorded', $this->send($sent, keep: false, corrects: true)['state']);

        self::assertSame([11.42, 8.63], [$this->saved(11000)->getFuelQuantity(), $this->saved(20200)->getFuelQuantity()]);
        self::assertTrue($this->saved(20200)->getId()->equals($ids[0]));
        self::assertTrue($this->saved(11000)->getId()->equals($ids[1]));
        self::assertCount(3, $this->refuellings());
    }

    public function testTheFormBeginsWithThoseWhoWereThereTheLastTimeInTheirOrder(): void
    {
        $second = $this->addBike('rider', null, 'Virago');
        [$tracer, $virago] = [(string) $this->bike->getId(), (string) $second->getId()];
        self::assertSame([$tracer], $this->last(), 'The only one that was refuelled so far.');

        $sent = $this->joint($second);
        $sent['turns'] = [['reading' => 2.0, 'vehicle' => null, 'name' => '', 'odometer' => null], ['reading' => 11.0] + $sent['turns'][1], ['reading' => 12.0] + $sent['turns'][2], ['reading' => 20.0] + $sent['turns'][0]];
        $this->send(['time' => '10:00'] + $sent);
        self::assertSame([$virago, 'Maja', $tracer], $this->last(), 'Who was there before the rider came is not one of them.');
        self::assertSame($virago, $this->rider->getCrawler()->filter('#refueling_bike option[selected]')->attr('value'));

        // Opened for one vehicle it is about that one.
        self::assertNull($this->rider->request('GET', '/dashboard/refueling/new/'.$tracer)->filter('.pump')->attr('data-last'));

        // One that was added later for a day before does not count, and the next one alone does.
        $this->send(['day' => $this->day(-3)] + $this->stop(20100, 3));
        self::assertSame([$virago, 'Maja', $tracer], $this->last());
        $this->send(['time' => '12:00'] + $this->stop(20300, 4));
        self::assertSame([$tracer], $this->last());
    }

    public function testTheLastOfSeveralThatAreSentAtOnceIsToldByItsTime(): void
    {
        $second = $this->addBike('rider', null, 'Virago');
        $this->send(['time' => '15:00'] + $this->joint($second));
        $this->send(['time' => '09:00'] + $this->stop(20100, 1));

        self::assertCount(3, $this->last());
    }

    public function testAVehicleThatIsGoneIsNotAmongTheLast(): void
    {
        $this->enforceForeignKeys();
        $this->rider = $this->browserInEnglish('rider');
        $second = $this->addBike('rider', null, 'Virago');
        $this->send($this->joint($second));
        $page = $this->rider->request('GET', '/dashboard/refueling/'.$this->saved(11000)->getId().'/edit');
        $this->rider->submit($page->filter('form[action$="/delete"]')->form());

        self::assertSame([(string) $this->bike->getId(), 'Maja'], $this->last());
    }

    public function testSomebodyElseCanBeTheFirstInTheLineWithANameAndAnOdometer(): void
    {
        $sent = $this->joint($this->addBike('rider', null, 'Virago'));
        $last = array_pop($sent['turns']);
        $sent['turns'] = [['reading' => 4.0, 'odometer' => 7000] + $last, ...$sent['turns']];
        self::assertSame('recorded', $this->send($sent)['state']);
        self::assertSame(7.42, $this->saved(20200)->getFuelQuantity());

        $page = $this->rider->request('GET', '/dashboard/refueling/'.$this->saved(20200)->getId().'/edit');
        $page = $this->rider->click($page->selectLink('Correct together')->link());
        $first = json_decode($page->filter('.pump')->attr('data-waiting'), true, 512, JSON_THROW_ON_ERROR)['stop']['turns'][0];
        self::assertSame([null, 'Maja', 7000], [$first['vehicle'], $first['name'], $first['odometer']]);
    }

    public function testOnceOneOfThemHasOtherFiguresEachStandsForItself(): void
    {
        $second = $this->addBike('rider', null, 'Virago');
        $stop = $this->joint($second);
        $this->send($stop);

        $url = '/dashboard/refueling/'.$this->saved(11000)->getId();
        $form = $this->rider->request('GET', $url.'/edit')->filter('form[name="refueling"]')->form();
        $form['refueling[odometer]'] = '11005';
        $this->rider->submit($form);
        self::assertCount(1, $this->rider->request('GET', $url.'/edit')->selectLink('Correct together'), 'The pump has nothing to do with the odometer.');

        $form = $this->rider->request('GET', $url.'/edit')->filter('form[name="refueling"]')->form();
        $form['refueling[fuelQuantity]'] = '8.00';
        $this->rider->submit($form);
        self::assertCount(0, $this->rider->request('GET', $url.'/edit')->selectLink('Correct together'));
        $this->rider->request('GET', $url.'/together');
        self::assertResponseRedirects($url.'/edit');
        self::assertStringContainsString('has changed in the meantime', $this->send($stop, keep: false, corrects: true)['problems'][0]['message']);
        self::assertSame(8.0, $this->saved(11005)->getFuelQuantity());
    }

    public function testTheEurosOfAllOfThemAreEnteredOnce(): void
    {
        $second = $this->addBike('rider', null, 'Virago');
        $this->send(['paid' => 12000, 'currency' => 'HUF'] + $this->joint($second));

        $page = $this->rider->request('GET', '/dashboard/waiting');
        self::assertCount(1, $page->filter('.waiting'));
        self::assertStringContainsString("12,000\u{00A0}HUF", $page->filter('.waiting')->text());
        self::assertStringContainsString('Tracer 11.42 l, Virago 8.63 l', $page->filter('.waiting')->text());

        $this->rider->submit($page->filter('.waiting__form')->form(), [$page->filter('.waiting__form input[inputmode]')->attr('name') => '38.72']);
        self::assertSame([17.69, 13.36], [$this->saved(20200)->getPrice(), $this->saved(11000)->getPrice()]);
        self::assertCount(1, $this->rider->request('GET', '/dashboard/refueling/'.$this->saved(11000)->getId().'/edit')->selectLink('Correct together'));
        self::assertCount(0, $this->rider->request('GET', '/dashboard/waiting')->filter('.waiting'));
    }

    public function testAnotherRiderCannotCorrectThem(): void
    {
        $second = $this->addBike('rider', null, 'Virago');
        $stop = $this->joint($second);
        $this->send($stop);
        $id = $this->saved(20200)->getId();

        $other = $this->browserInEnglish('other-rider');
        self::assertSame('rejected', $this->send($stop, browser: $other, user: (string) $this->user('other-rider')->getId(), corrects: true)['state']);
        $other->request('GET', '/dashboard/refueling/'.$id.'/together');
        self::assertResponseStatusCodeSame(403);
    }

    public function testAStopGoesWithItsLastVehicle(): void
    {
        $second = $this->addBike('rider', null, 'Second');
        $both = $this->stop(20200, 10);
        $both['turns'][] = ['vehicle' => (string) $second->getId(), 'odometer' => 11000, 'reading' => 18];
        self::assertSame('recorded', $this->send($both)['state']);
        self::assertSame('waiting', $this->send($this->stop(19000, 10))['state']);

        $remover = static::getContainer()->get(VehicleRemover::class);
        $remover->remove($this->reload(Bike::class, $this->bike));
        self::assertSame(1, $this->howMany(PumpStop::class), 'The one with another vehicle stays.');
        self::assertCount(1, $this->refuellings());

        $remover->remove($this->reload(Bike::class, $second));
        self::assertSame(0, $this->howMany(PumpStop::class));
        self::assertSame(0, $this->howMany(PumpTurn::class));
    }

    private function stop(int $odometer, float $litres, array $more = []): array
    {
        return $more + [
            'id' => (string) Uuid::uuid4(),
            'day' => $this->day(0),
            'time' => null,
            'latitude' => null,
            'longitude' => null,
            'paid' => 15.5,
            'currency' => 'EUR',
            'euros' => null,
            'comment' => '',
            'turns' => [['vehicle' => (string) $this->bike->getId(), 'name' => '', 'odometer' => $odometer, 'reading' => $litres, 'full' => true, 'follows' => true]],
        ];
    }

    private function joint(Bike $second): array
    {
        return ['paid' => 38.72] + [
            'turns' => [
                ['vehicle' => (string) $this->bike->getId(), 'odometer' => 20200, 'reading' => 11.42],
                ['vehicle' => (string) $second->getId(), 'odometer' => 11000, 'reading' => 20.05],
                ['vehicle' => null, 'name' => 'Maja', 'odometer' => null, 'reading' => 25],
            ],
        ] + $this->stop(20200, 1);
    }

    /**
     * @return list<string> the ids of the vehicles the form begins with, and the names of those of somebody else
     */
    private function last(): array
    {
        $last = json_decode($this->rider->request('GET', '/dashboard/refueling/new')->filter('.pump')->attr('data-last'), true, 512, JSON_THROW_ON_ERROR);

        return array_map(static fn (array $one): string => $one['vehicle'] ?? $one['name'], $last);
    }

    private function day(int $offset): string
    {
        return (new \DateTime(sprintf('today %+d days', $offset)))->format('Y-m-d');
    }

    private function send(array $stop, bool $keep = true, ?KernelBrowser $browser = null, ?string $user = null, bool $corrects = false, bool $late = false): array
    {
        $browser ??= $this->rider;
        $browser->request('POST', '/dashboard/pump-stops', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'user' => $user ?? (string) $this->user('rider')->getId(),
            'keep' => $keep,
            'corrects' => $corrects,
            'late' => $late,
            'stop' => $stop,
        ], JSON_THROW_ON_ERROR));
        $this->entityManager()->clear();

        return json_decode((string) $browser->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function messagesOn(string $url): array
    {
        return $this->rider->request('GET', $url)->filter('.messages .alert')->each(static fn (Crawler $message): string => trim($message->text()));
    }

    private function howMany(string $class): int
    {
        return $this->entityManager()->getRepository($class)->count([]);
    }

    /**
     * @return Refueling[]
     */
    private function refuellings(): array
    {
        $this->entityManager()->clear();

        return $this->entityManager()->getRepository(Refueling::class)->findAll();
    }

    private function saved(int $odometer): Refueling
    {
        $this->entityManager()->clear();

        return $this->entityManager()->getRepository(Refueling::class)->findOneBy(['odometer' => $odometer]);
    }
}
