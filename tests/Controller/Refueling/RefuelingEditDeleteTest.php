<?php

namespace App\Tests\Controller\Refueling;

use App\Entity\Bike\Bike;
use App\Entity\Refueling\Refueling;
use App\Tests\Support\CatalogueWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * A refuelling can be corrected and deleted by the owner of its vehicle, and
 * the others stay chained in the order they happened: each one measures its
 * distance from the one before it, and the vehicle knows the latest one.
 */
class RefuelingEditDeleteTest extends CatalogueWebTestCase
{
    private Bike $bike;
    private Refueling $first;
    private Refueling $second;
    private Refueling $third;

    protected function setUp(): void
    {
        $this->enforceForeignKeys();
        parent::setUp();

        // Bought at 10,000 km; three fill-ups ten days apart.
        $this->bike = $this->addBike('rider', null, 'Tracer');
        $this->first = $this->addRefueling($this->bike, 'today -30 days', 10200, 12);
        $this->second = $this->addRefueling($this->bike, 'today -20 days', 10500, 15);
        $this->third = $this->addRefueling($this->bike, 'today -10 days', 10900, 20);
    }

    public function testTheDatabaseHoldsRowsToTheirForeignKeys(): void
    {
        // Otherwise the tests below would pass whatever order rows are deleted in.
        $connection = $this->entityManager()->getConnection();
        self::assertSame(1, (int) $connection->fetchOne('PRAGMA foreign_keys'));
        self::assertNotEmpty($connection->fetchAllAssociative('PRAGMA foreign_key_list(refueling)'));
        self::assertNotEmpty($connection->fetchAllAssociative('PRAGMA foreign_key_list(bike)'));
    }

    public function testTheListOffersEditAndDeleteForEachRefuelling(): void
    {
        $rider = $this->browserInEnglish('rider');
        $crawler = $rider->request('GET', '/dashboard/refueling?bike='.$this->bike->getId());
        self::assertResponseIsSuccessful();

        foreach ([$this->first, $this->second, $this->third] as $refueling) {
            self::assertCount(1, $crawler->filter('a[href="/dashboard/refueling/'.$refueling->getId().'/edit"]'));
            $delete = $crawler->filter('form[action="/dashboard/refueling/'.$refueling->getId().'/delete"]');
            self::assertCount(1, $delete);
            self::assertSame('post', strtolower((string) $delete->attr('method')));
            self::assertStringContainsString('Delete this refuelling?', (string) $delete->attr('data-confirm'));
            self::assertNotEmpty($delete->filter('input[name="_token"]')->attr('value'));
        }

        // The same on the page of the vehicle.
        $crawler = $rider->request('GET', '/dashboard/bike/'.$this->bike->getId());
        self::assertResponseIsSuccessful();
        self::assertCount(3, $crawler->filter('#bike-refuelings a[href$="/edit"]'));
        self::assertCount(3, $crawler->filter('#bike-refuelings form[action$="/delete"]'));
    }

    public function testTheEditPageShowsWhatWasRecordedAndKeepsTheVehicle(): void
    {
        $rider = $this->browserInEnglish('rider');
        $crawler = $rider->request('GET', $this->editUrl($this->second));
        self::assertResponseIsSuccessful();

        self::assertSame('Edit refuelling', trim($crawler->filter('h1')->text()));
        $form = $crawler->filter('form[name="refueling"]')->form();
        self::assertSame($this->day('today -20 days'), $form['refueling[datetime]']->getValue());
        self::assertSame('10500', $form['refueling[odometer]']->getValue());
        self::assertSame('15', $form['refueling[fuelQuantity]']->getValue());
        self::assertTrue($form['refueling[isTankFull]']->hasValue());
        self::assertTrue($form['refueling[isNotBreakingContinuum]']->hasValue());

        // The vehicle is said, not offered; nothing fills in a place or today's date.
        self::assertSame('Tracer', trim($crawler->filter('#refueling-vehicle')->text()));
        self::assertFalse($form->has('refueling[bike]'));
        self::assertFalse($form->has('refueling[latitude]'));
        self::assertCount(0, $crawler->filter('#datetimepicker1, #refresh-location, #refueling-relative-mileage'));
        self::assertCount(1, $crawler->filter('input.js-date-picker'));
        self::assertStringNotContainsString('js/refueling/new', $rider->getResponse()->getContent());
    }

    public function testCorrectingARefuellingChangesItsConsumptionAndThatOfTheNext(): void
    {
        $rider = $this->browserInEnglish('rider');
        $this->correct($rider, $this->second, ['refueling[odometer]' => '10600', 'refueling[fuelQuantity]' => '16', 'refueling[comment]' => 'Typed it wrong']);

        self::assertResponseRedirects('/dashboard/refueling?bike='.$this->bike->getId());
        self::assertSame(['Refuelling updated.'], $this->flashes($rider));

        $second = $this->reload(Refueling::class, $this->second);
        self::assertSame(10600, $second->getOdometer());
        self::assertSame(16.0, (float) $second->getFuelQuantity());
        self::assertSame('Typed it wrong', $second->getComment());
        self::assertSame(400, $second->getDistance());
        self::assertEqualsWithDelta(4.0, $second->getConsumption(), 0.001);
        self::assertNotNull($second->getUpdatedBy());

        $third = $this->entityManager()->find(Refueling::class, $this->third->getId());
        self::assertSame((string) $second->getId(), (string) $third->getPreviousRefueling()->getId());
        self::assertSame(300, $third->getDistance());

        $bike = $this->entityManager()->find(Bike::class, $this->bike->getId());
        self::assertSame((string) $third->getId(), (string) $bike->getLastRefueling()->getId());
        self::assertSame(10900, $bike->getOdometer());
    }

    public function testSayingThatTheTankWasNotFilledMovesItsLitresToTheNextFullOne(): void
    {
        $rider = $this->browserInEnglish('rider');
        $this->correct($rider, $this->second, ['refueling[fuelQuantity]' => '16'], ['refueling[isTankFull]']);

        $second = $this->reload(Refueling::class, $this->second);
        self::assertFalse($second->isTankFull());
        self::assertNull($second->getConsumption());

        $third = $this->entityManager()->find(Refueling::class, $this->third->getId());
        self::assertSame($third->getFuelQuantity() + 16.0, $third->getMeasuredFuel());
        self::assertSame(700, $third->getMeasuredDistance());

        // Only the last one is listed: the full tank it is measured from is outside the period.
        $from = \DateTimeImmutable::createFromInterface($third->getDate())->modify('-1 day')->getTimestamp();
        $list = $rider->request('GET', '/dashboard/refueling?bike='.$this->bike->getId().'&dateFrom='.$from);
        self::assertCount(1, $list->filter('.workshop-table--refueling tbody tr'));
        self::assertStringContainsString(number_format($third->getMeasuredFuel() / 7, 2).' l/100km', $list->filter('.workshop-table--refueling')->text());
    }

    public function testTheListSaysWhyARefuellingHasNoConsumption(): void
    {
        $rider = $this->browserInEnglish('rider');
        $this->correct($rider, $this->second, [], ['refueling[isTankFull]']);

        foreach (['/dashboard/refueling?bike='.$this->bike->getId(), '/dashboard/bike/'.$this->bike->getId(), '/dashboard/refueling'] as $url) {
            $rows = $rider->request('GET', $url)->filter('.workshop-table--refueling tbody tr');
            self::assertResponseIsSuccessful();
            self::assertCount(3, $rows, $url);
            [$third, $second, $first] = [$rows->eq(0)->text(), $rows->eq(1)->text(), $rows->eq(2)->text()];

            self::assertStringContainsString('l/100km', $third, $url);
            self::assertStringContainsString('Partly filled, counts with the next full tank', $second, $url);
            self::assertStringContainsString('Measuring starts here', $first, $url);
            foreach ([$second, $first] as $row) {
                self::assertStringNotContainsString('l/100km', $row, $url);
                self::assertStringNotContainsString('performing', $row, $url);
            }
            // The only tank measured is the average: neither better nor worse.
            self::assertStringNotContainsString('performing', $third, $url);
        }
    }

    public function testCorrectingTheDayKeepsTheTimeThatWasRecorded(): void
    {
        // Recorded with the time of day; the form shows and sends the day only.
        $second = $this->entityManager()->find(Refueling::class, $this->second->getId());
        (new \ReflectionProperty(Refueling::class, 'datetime'))->setValue($second, new \DateTime('today -20 days 14:35'));
        $this->entityManager()->flush();
        $recorded = $this->reload(Refueling::class, $this->second)->getDate()->format('Y-m-d H:i:s');
        self::assertStringEndsWith('14:35:00', $recorded);

        $rider = $this->browserInEnglish('rider');
        $this->correct($rider, $this->second, ['refueling[price]' => '31.5']);
        self::assertSame(['Refuelling updated.'], $this->flashes($rider));

        $second = $this->reload(Refueling::class, $this->second);
        self::assertSame($recorded, $second->getDate()->format('Y-m-d H:i:s'));
        self::assertSame(31.5, (float) $second->getPrice());
    }

    public function testMovingARefuellingToAnotherDayPutsTheChainInOrderAgain(): void
    {
        // The first one was entered a month too early: it is in fact the latest.
        $rider = $this->browserInEnglish('rider');
        $this->correct($rider, $this->first, ['refueling[datetime]' => $this->day('today -2 days'), 'refueling[odometer]' => '11200']);
        self::assertSame(['Refuelling updated.'], $this->flashes($rider));

        $first = $this->reload(Refueling::class, $this->first);
        $second = $this->entityManager()->find(Refueling::class, $this->second->getId());
        $third = $this->entityManager()->find(Refueling::class, $this->third->getId());

        self::assertNull($second->getPreviousRefueling(), 'The second one is the first now.');
        self::assertSame((string) $second->getId(), (string) $third->getPreviousRefueling()->getId());
        self::assertSame((string) $third->getId(), (string) $first->getPreviousRefueling()->getId());
        self::assertSame(300, $first->getDistance());

        $bike = $this->entityManager()->find(Bike::class, $this->bike->getId());
        self::assertSame((string) $first->getId(), (string) $bike->getLastRefueling()->getId());
        self::assertSame(11200, $bike->getOdometer());
    }

    public function testAReadingIsNotMeasuredAgainstItself(): void
    {
        // Five days earlier and 100 km more: fine between its neighbours,
        // though above what it said itself on the day it is moved away from.
        $rider = $this->browserInEnglish('rider');
        $this->correct($rider, $this->second, ['refueling[datetime]' => $this->day('today -25 days'), 'refueling[odometer]' => '10600']);
        self::assertSame(['Refuelling updated.'], $this->flashes($rider));

        $second = $this->reload(Refueling::class, $this->second);
        self::assertSame(10600, $second->getOdometer());
        self::assertSame($this->day('today -25 days'), $second->getDate()->format('j. n. Y'));
    }

    public function testAnOdometerThatDoesNotFitBetweenItsNeighboursIsRefused(): void
    {
        $rider = $this->browserInEnglish('rider');

        // Above the reading of the refuelling ten days later.
        $crawler = $this->correct($rider, $this->second, ['refueling[odometer]' => '11000']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            'Odometer can be at most 10900 km, the reading recorded on '.$this->day('today -10 days').'.',
            $crawler->filter('.form-error-list')->text()
        );

        // Below the reading of the refuelling ten days earlier.
        $crawler = $this->correct($rider, $this->second, ['refueling[odometer]' => '10100']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            'Odometer must be at least 10200 km, the reading recorded on '.$this->day('today -30 days').'.',
            $crawler->filter('.form-error-list')->text()
        );

        // Below the reading the vehicle was bought with.
        $crawler = $this->correct($rider, $this->first, ['refueling[odometer]' => '9000']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Odometer must be at least 10000 km, the reading at purchase.', $crawler->filter('.form-error-list')->text());

        // The same reading on another day is judged for that day.
        $crawler = $this->correct($rider, $this->second, ['refueling[datetime]' => $this->day('today -5 days')]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Odometer must be at least 10900 km', $crawler->filter('.form-error-list')->text());

        $this->entityManager()->clear();
        self::assertSame(10200, $this->entityManager()->find(Refueling::class, $this->first->getId())->getOdometer());
        $second = $this->entityManager()->find(Refueling::class, $this->second->getId());
        self::assertSame(10500, $second->getOdometer());
        self::assertSame($this->day('today -20 days'), $second->getDate()->format('j. n. Y'));
        self::assertNull($second->getUpdatedBy());
    }

    public function testAReadingThatWasAlreadyOutOfLineDoesNotStopAnotherCorrection(): void
    {
        // Recorded before readings were checked against their neighbours.
        $second = $this->entityManager()->find(Refueling::class, $this->second->getId());
        (new \ReflectionProperty(Refueling::class, 'odometer'))->setValue($second, 10100);
        $this->entityManager()->flush();

        $rider = $this->browserInEnglish('rider');
        $this->correct($rider, $this->second, ['refueling[price]' => '18']);
        self::assertSame(['Refuelling updated.'], $this->flashes($rider));

        $second = $this->reload(Refueling::class, $this->second);
        self::assertSame(10100, $second->getOdometer());
        self::assertSame(18.0, (float) $second->getPrice());
    }

    public function testSayingThatSomethingIsMissingBeforeItStartsANewChainAndBack(): void
    {
        $rider = $this->browserInEnglish('rider');
        $this->correct($rider, $this->second, [], ['refueling[isNotBreakingContinuum]']);
        self::assertSame(['Refuelling updated.'], $this->flashes($rider));

        $second = $this->reload(Refueling::class, $this->second);
        self::assertNull($second->getPreviousRefueling());
        self::assertNull($second->getConsumption());
        $third = $this->entityManager()->find(Refueling::class, $this->third->getId());
        self::assertSame((string) $second->getId(), (string) $third->getPreviousRefueling()->getId());

        // The form remembers it, and takes it back.
        $form = $rider->request('GET', $this->editUrl($this->second))->filter('form[name="refueling"]')->form();
        self::assertFalse($form['refueling[isNotBreakingContinuum]']->hasValue());
        $form['refueling[isNotBreakingContinuum]']->tick();
        $rider->submit($form);
        self::assertSame(['Refuelling updated.'], $this->flashes($rider));

        $second = $this->reload(Refueling::class, $this->second);
        self::assertSame((string) $this->first->getId(), (string) $second->getPreviousRefueling()->getId());
        self::assertSame(300, $second->getDistance());
    }

    public function testDeletingARefuellingInTheMiddleLinksTheNextToTheOneBefore(): void
    {
        $rider = $this->browserInEnglish('rider');
        $this->delete($rider, $this->second);

        self::assertResponseRedirects('/dashboard/refueling?bike='.$this->bike->getId());
        self::assertSame(['Refuelling deleted.'], $this->flashes($rider));

        $this->entityManager()->clear();
        self::assertNull($this->entityManager()->find(Refueling::class, $this->second->getId()));
        self::assertCount(2, $this->entityManager()->getRepository(Refueling::class)->findAll());

        $third = $this->entityManager()->find(Refueling::class, $this->third->getId());
        self::assertSame((string) $this->first->getId(), (string) $third->getPreviousRefueling()->getId());
        self::assertSame(700, $third->getDistance());

        $bike = $this->entityManager()->find(Bike::class, $this->bike->getId());
        self::assertCount(2, $bike->getRefuelings());
        self::assertSame((string) $third->getId(), (string) $bike->getLastRefueling()->getId());
    }

    public function testDeletingTheLatestRefuellingMovesTheVehicleBackToTheOneBefore(): void
    {
        $rider = $this->browserInEnglish('rider');
        $this->delete($rider, $this->third);
        self::assertSame(['Refuelling deleted.'], $this->flashes($rider));

        $bike = $this->reload(Bike::class, $this->bike);
        self::assertSame((string) $this->second->getId(), (string) $bike->getLastRefueling()->getId());
        self::assertSame(10500, $bike->getOdometer());

        // Down to none: the vehicle is back at the reading it was bought with.
        $this->delete($rider, $this->first);
        self::assertSame(['Refuelling deleted.'], $this->flashes($rider));
        $this->delete($rider, $this->second);
        self::assertSame(['Refuelling deleted.'], $this->flashes($rider));

        $bike = $this->reload(Bike::class, $this->bike);
        self::assertNull($bike->getLastRefueling());
        self::assertCount(0, $bike->getRefuelings());
        self::assertSame(10000, $bike->getOdometer());
        self::assertCount(0, $this->entityManager()->getRepository(Refueling::class)->findAll());
    }

    public function testDeletingTheStartOfAChainLeavesTheGapBeforeTheNext(): void
    {
        // Something was not recorded before the second one.
        $rider = $this->browserInEnglish('rider');
        $this->correct($rider, $this->second, [], ['refueling[isNotBreakingContinuum]']);
        self::assertSame(['Refuelling updated.'], $this->flashes($rider));

        $this->delete($rider, $this->second);
        self::assertSame(['Refuelling deleted.'], $this->flashes($rider));

        // The third must not measure from the first: fuel is missing in between.
        $third = $this->reload(Refueling::class, $this->third);
        self::assertNull($third->getPreviousRefueling());
        self::assertNull($third->getConsumption());
    }

    public function testARefuellingEnteredForAPastDayGoesWhereItBelongs(): void
    {
        $rider = $this->browserInEnglish('rider');

        // It has to fit between the readings around that day.
        $crawler = $this->enter($rider, $this->day('today -25 days'), 10550);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Odometer can be at most 10500 km', $crawler->filter('.form-error-list')->text());
        self::assertCount(3, $this->entityManager()->getRepository(Refueling::class)->findAll());

        $this->enter($rider, $this->day('today -25 days'), 10350);
        self::assertResponseRedirects('/dashboard/refueling?bike='.$this->bike->getId());
        $rider->followRedirect();

        $this->entityManager()->clear();
        $all = $this->entityManager()->getRepository(Refueling::class)->findBy(['odometer' => 10350]);
        self::assertCount(1, $all);
        $entered = $all[0];
        self::assertSame((string) $this->first->getId(), (string) $entered->getPreviousRefueling()->getId());
        self::assertSame(150, $entered->getDistance());

        $second = $this->entityManager()->find(Refueling::class, $this->second->getId());
        self::assertSame((string) $entered->getId(), (string) $second->getPreviousRefueling()->getId());
        self::assertSame(150, $second->getDistance());

        $bike = $this->entityManager()->find(Bike::class, $this->bike->getId());
        self::assertSame((string) $this->third->getId(), (string) $bike->getLastRefueling()->getId());
    }

    public function testEnteringTheRefuellingThatWasMissingClosesTheGap(): void
    {
        // Something was not recorded before the second one...
        $rider = $this->browserInEnglish('rider');
        $this->correct($rider, $this->second, [], ['refueling[isNotBreakingContinuum]']);
        self::assertSame(['Refuelling updated.'], $this->flashes($rider));
        self::assertNull($this->reload(Refueling::class, $this->second)->getPreviousRefueling());

        // ...and here it is.
        $this->enter($rider, $this->day('today -25 days'), 10350);
        self::assertResponseRedirects('/dashboard/refueling?bike='.$this->bike->getId());

        $this->entityManager()->clear();
        $entered = $this->entityManager()->getRepository(Refueling::class)->findOneBy(['odometer' => 10350]);
        $second = $this->entityManager()->find(Refueling::class, $this->second->getId());
        self::assertSame((string) $entered->getId(), (string) $second->getPreviousRefueling()->getId());
        self::assertSame(150, $second->getDistance());
        self::assertSame((string) $this->first->getId(), (string) $entered->getPreviousRefueling()->getId());
    }

    public function testOnlyTheOwnerCanCorrectOrDeleteARefuelling(): void
    {
        $other = $this->browserInEnglish('other-rider');
        $other->request('GET', $this->editUrl($this->second));
        self::assertResponseStatusCodeSame(403);
        $other->request('POST', $this->editUrl($this->second), ['refueling' => ['odometer' => '10450']]);
        self::assertResponseStatusCodeSame(403);

        // With a token of their own, from their own list.
        $ownBike = $this->addBike('other-rider', null, 'Vespa');
        $own = $this->addRefueling($ownBike, 'today -3 days', 10100);
        $other = $this->browserInEnglish('other-rider');
        $token = $this->deleteToken($other, $ownBike, $own);
        $other->request('POST', '/dashboard/refueling/'.$this->second->getId().'/delete', ['_token' => $token]);
        self::assertResponseStatusCodeSame(403);

        // Signed out: to the sign-in page.
        $anonymous = $this->browser(null);
        $anonymous->request('GET', $this->editUrl($this->second));
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $anonymous->getResponse()->headers->get('Location'));
        $anonymous->request('POST', '/dashboard/refueling/'.$this->second->getId().'/delete');
        self::assertResponseRedirects();

        $second = $this->reload(Refueling::class, $this->second);
        self::assertNotNull($second);
        self::assertSame(10500, $second->getOdometer());
        self::assertCount(4, $this->entityManager()->getRepository(Refueling::class)->findAll());
    }

    public function testDeletingNeedsTheTokenOfThePageAndAPost(): void
    {
        $rider = $this->browserInEnglish('rider');
        $rider->request('POST', '/dashboard/refueling/'.$this->second->getId().'/delete', ['_token' => 'made-up']);
        self::assertResponseStatusCodeSame(403);
        $rider->request('POST', '/dashboard/refueling/'.$this->second->getId().'/delete');
        self::assertResponseStatusCodeSame(403);
        $rider->request('GET', '/dashboard/refueling/'.$this->second->getId().'/delete');
        self::assertResponseStatusCodeSame(405);

        self::assertNotNull($this->reload(Refueling::class, $this->second));
    }

    private function editUrl(Refueling $refueling): string
    {
        return '/dashboard/refueling/'.$refueling->getId().'/edit';
    }

    /**
     * The day the way the forms and pages write it.
     */
    private function day(string $when): string
    {
        return (new \DateTime($when))->format('j. n. Y');
    }

    /**
     * Opens the edit page of a refuelling, changes the given fields and saves.
     *
     * @param array<string, string> $values
     * @param list<string>          $untick checkboxes to clear
     */
    private function correct(KernelBrowser $client, Refueling $refueling, array $values, array $untick = [])
    {
        $crawler = $client->request('GET', $this->editUrl($refueling));
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="refueling"]')->form();
        foreach ($values as $field => $value) {
            $form[$field] = $value;
        }
        foreach ($untick as $field) {
            $form[$field]->untick();
        }

        return $client->submit($form);
    }

    private function deleteToken(KernelBrowser $client, Bike $bike, Refueling $refueling): string
    {
        $crawler = $client->request('GET', '/dashboard/refueling?bike='.$bike->getId());
        self::assertResponseIsSuccessful();

        return (string) $crawler->filter('form[action="/dashboard/refueling/'.$refueling->getId().'/delete"] input[name="_token"]')->attr('value');
    }

    private function delete(KernelBrowser $client, Refueling $refueling): void
    {
        $token = $this->deleteToken($client, $this->bike, $refueling);
        $client->request('POST', '/dashboard/refueling/'.$refueling->getId().'/delete', ['_token' => $token]);
    }

    private function enter(KernelBrowser $client, string $date, int $odometer)
    {
        $crawler = $client->request('GET', '/dashboard/refueling/new/'.$this->bike->getId());
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form')->form();
        $form['refueling[datetime]'] = $date;
        $form['refueling[odometer]'] = (string) $odometer;
        $form['refueling[fuelQuantity]'] = '8';
        $form['refueling[price]'] = '14';
        $form['refueling[isTankFull]']->tick();
        $form['refueling[isNotBreakingContinuum]']->tick();

        return $client->submit($form);
    }
}
