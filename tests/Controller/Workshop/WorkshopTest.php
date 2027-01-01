<?php

namespace App\Tests\Controller\Workshop;

use App\Entity\Workshop\CreateWorkshopCommand;
use App\Entity\Workshop\Workshop;
use App\Tests\Support\CatalogueWebTestCase;

/**
 * A rider adds, renames and deletes the places where services are done.
 */
final class WorkshopTest extends CatalogueWebTestCase
{
    protected function setUp(): void
    {
        $this->enforceForeignKeys();
        parent::setUp();
    }

    public function testAWorkshopIsAddedAndCanThenBeChosenForAService(): void
    {
        $bike = $this->addBike('rider', null);
        $rider = $this->browserInEnglish('rider');
        $rider->click($rider->request('GET', '/dashboard/workshop')->filter('main')->selectLink('Add workshop')->link());
        $rider->submitForm('Save', ['workshop[name]' => '  Home garage ']);
        self::assertSame(['The workshop is saved.'], $this->flashes($rider));
        self::assertSame('Home garage', $rider->getCrawler()->filter('h1')->text());

        $choices = $rider->request('GET', '/dashboard/maintenance/new/'.$bike->getId())->filter('select[name="maintenance[workshop]"] option[value!=""]');
        self::assertSame(['Home garage'], $choices->each(static fn ($option): string => $option->text()));
        self::assertNull($this->entityManager()->getRepository(Workshop::class)->findOneBy([])->getInviteCode(), 'it is open to nobody yet');
    }

    public function testAServiceDoneElsewhereLeadsToAWorkshopAndBack(): void
    {
        $bike = $this->addBike('rider', null);
        $rider = $this->browserInEnglish('rider');
        $form = '/dashboard/maintenance/new/'.$bike->getId();
        $rider->click($rider->request('GET', $form)->filter('form[name="maintenance"]')->selectLink('Add workshop')->link());

        $rider->submitForm('Save', ['workshop[name]' => 'Home garage']);
        self::assertResponseRedirects($form);
        $rider->followRedirect();
        self::assertResponseIsSuccessful();
    }

    public function testTheWayBackLeadsOnlyToAVehicle(): void
    {
        $rider = $this->browserInEnglish('rider');
        $rider->request('GET', '/dashboard/workshop/new?vehicle=//example.test');
        $rider->submitForm('Save', ['workshop[name]' => 'Home garage']);
        self::assertMatchesRegularExpression('~^/dashboard/workshop/[0-9a-f-]{36}$~', (string) $rider->getResponse()->headers->get('Location'));
    }

    /**
     * @dataProvider wrongNames
     */
    public function testAWorkshopNeedsAName(string $name, string $message): void
    {
        $rider = $this->browserInEnglish('rider');
        $rider->request('GET', '/dashboard/workshop/new');
        $page = $rider->submitForm('Save', ['workshop[name]' => $name]);

        self::assertFalse($rider->getResponse()->isRedirect());
        self::assertStringContainsString($message, $page->filter('form[name="workshop"]')->text());
        self::assertSame(0, $this->entityManager()->getRepository(Workshop::class)->count([]));
    }

    public function wrongNames(): iterable
    {
        yield 'nothing' => ['', 'Enter the name of the workshop.'];
        yield 'only spaces' => ['   ', 'Enter the name of the workshop.'];
        yield 'too long' => [str_repeat('a', 256), 'The name can have at most 255 characters.'];
    }

    public function testItsOwnerRenamesItAndNobodyElse(): void
    {
        $url = '/dashboard/workshop/'.$this->addWorkshop('rider', 'Home garage')->getId();
        foreach (['other-rider', 'admin'] as $who) {
            $client = $this->browserInEnglish($who);
            $client->request('GET', $url.'/edit');
            self::assertResponseStatusCodeSame(404, $who);
            $client->request('POST', $url.'/delete');
            self::assertResponseStatusCodeSame(404, $who);
            $client->request('POST', $url.'/invitation');
            self::assertResponseStatusCodeSame(404, $who);
        }

        $rider = $this->browserInEnglish('rider');
        $rider->request('GET', $url.'/edit');
        $rider->submitForm('Save', ['workshop[name]' => 'Barn']);
        self::assertSame(['The workshop is saved.'], $this->flashes($rider));
        self::assertSame('Barn', $rider->getCrawler()->filter('h1')->text());
    }

    public function testAWorkshopWithoutServicesIsDeletedEvenWhenItHasRiders(): void
    {
        $workshop = $this->addWorkshop('other-rider', 'Fast Fix');
        $bike = (string) $this->addBike('rider', null)->getId();
        $workshop->invite($this->user('other-rider'));
        $this->save($workshop);
        $rider = $this->browserInEnglish('rider');
        $link = '/dashboard/workshop/join/'.$workshop->getInviteCode();
        $rider->request('POST', $link, ['_token' => $this->tokenFrom($rider, $link), 'vehicles' => [$bike]]);
        self::assertSame(['Sharing is saved.'], $this->flashes($rider));

        $mechanic = $this->browserInEnglish('other-rider');
        $mechanic->request('GET', '/dashboard/workshop/'.$workshop->getId().'/edit');
        $mechanic->submitForm('Delete this workshop');
        self::assertSame(['The workshop is deleted.'], $this->flashes($mechanic));
        self::assertNull($this->reload(Workshop::class, $workshop));
    }

    public function testAWorkshopWithServicesStays(): void
    {
        $this->addService($this->addBike('rider', null), 'today -3 days', 11000, []);
        $workshop = $this->entityManager()->getRepository(Workshop::class)->findOneBy([]);
        $url = '/dashboard/workshop/'.$workshop->getId();
        $rider = $this->browserInEnglish('rider');
        $page = $rider->request('GET', $url.'/edit');
        self::assertCount(0, $page->selectButton('Delete this workshop'));
        self::assertStringContainsString("so it can't be deleted", $page->filter('main')->text());

        // As if the page had been open since before the service was recorded.
        $token = $rider->request('GET', $url)->filter('#invitation form[action$="/invitation"] input[name="_token"]')->attr('value');
        $rider->request('POST', $url.'/delete', ['_token' => $token]);
        self::assertSame(["Services are recorded at this workshop, so it can't be deleted."], $this->flashes($rider));
        self::assertNotNull($this->reload(Workshop::class, $workshop));
    }

    public function testAHomeGarageLeadsToTheVehiclesOfItsOwner(): void
    {
        $bike = $this->addBike('rider', null, 'Tracer');
        $this->addService($bike, 'today -3 days', 11000, []);
        $workshop = $this->entityManager()->getRepository(Workshop::class)->findOneBy([]);
        $rider = $this->browserInEnglish('rider');
        $page = $rider->request('GET', '/dashboard/workshop/'.$workshop->getId())->filter('main');

        self::assertSame('/dashboard/bike/'.$bike->getId().'/services', $page->filter('#mine .leads__open')->attr('href'));
        self::assertStringContainsString('1 service, last '.(new \DateTime('today -3 days'))->format('j. n. Y'), $page->filter('#mine')->text());
        self::assertStringContainsString('Total work time1.0 h', $page->filter('.cells')->text());
        self::assertStringNotContainsString("You don't see the rest", $page->text());
        self::assertStringNotContainsString("Clients' vehicles", $page->text(), 'nobody was invited');
    }

    public function testTheListTellsOwnWorkshopsFromTheOnesVisited(): void
    {
        $this->addWorkshop('rider', 'Home garage');
        $visited = $this->addWorkshop('other-rider', 'Fast Fix');
        $visited->addClient($this->user('rider'), $this->user('rider'));
        $this->save($visited);
        $this->addWorkshop('other-rider', 'Unknown to the rider');

        $lists = $this->browserInEnglish('rider')->request('GET', '/dashboard/workshop')->filter('main .ledger');
        self::assertSame(['Home garage', 'Fast Fix'], $lists->filter('.leads__open')->each(static fn ($link): string => $link->text()));
        self::assertCount(2, $lists);

        $all = $this->browserInEnglish('admin')->request('GET', '/admin/workshop')->filter('main .leads__open');
        self::assertCount(3, $all);
        $rider = $this->browserInEnglish('rider');
        $rider->request('GET', '/admin/workshop');
        self::assertResponseStatusCodeSame(403);
        $rider->request('GET', '/anything/workshop');
        self::assertResponseStatusCodeSame(404);
    }

    private function addWorkshop(string $owner, string $name): Workshop
    {
        $command = new CreateWorkshopCommand();
        $command->name = $name;
        $user = $this->user($owner);
        $workshop = $user->createWorkshop($command);
        $workshop->addClient($user, $user);

        return $this->save($workshop);
    }
}
