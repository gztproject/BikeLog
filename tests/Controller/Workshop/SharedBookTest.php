<?php

namespace App\Tests\Controller\Workshop;

use App\Entity\Bike\Bike;
use App\Entity\Task\Task;
use App\Entity\Maintenance\Maintenance;
use App\Entity\Receipt\Receipt;
use App\Entity\Workshop\CreateWorkshopCommand;
use App\Entity\Workshop\VehicleShare;
use App\Entity\Workshop\Workshop;
use App\Tests\Support\CatalogueWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A rider shares the service book of a vehicle with a workshop: who sees what,
 * who writes what, and what is left when it ends. The rider is "rider", the
 * mechanic "other-rider", and "admin" is somebody who has nothing to do with it.
 */
final class SharedBookTest extends CatalogueWebTestCase
{
    private string $workshop;
    private string $tracer;
    private string $berlingo;

    /** @var array<string, string> */
    private array $tasks = [];

    /** @var string[] */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->enforceForeignKeys();
        parent::setUp();

        $model = $this->addModel('Tracer 900');
        foreach (['Oil change' => 1000, 'Chain' => 20000] as $name => $distance) {
            $task = $this->addTask($name);
            $this->addModelLine($model, $task, $distance);
            $this->tasks[$name] = (string) $task->getId();
        }
        $tracer = $this->addBike('rider', $model, 'Tracer');
        $this->tracer = (string) $tracer->getId();
        $this->berlingo = (string) $this->addBike('rider', null, 'Berlingo')->getId();

        $command = new CreateWorkshopCommand();
        $command->name = 'Fast Fix';
        $mechanic = $this->user('other-rider');
        $workshop = $mechanic->createWorkshop($command);
        $workshop->addClient($mechanic, $mechanic);
        $workshop->invite($mechanic);
        $this->workshop = (string) $this->save($workshop)->getId();
    }

    protected function tearDown(): void
    {
        array_map('unlink', array_merge(glob(static::getContainer()->getParameter('receipts_directory').'/*') ?: [], array_filter($this->sent, 'is_file')));
        parent::tearDown();
    }

    public function testNothingIsSharedUntilTheRiderChoosesIt(): void
    {
        $rider = $this->browserInEnglish('rider');
        $page = $rider->request('GET', $this->invitation());

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('The workshop Fast Fix (Other-rider Tester) invites you', $page->filter('main')->text());
        self::assertSame(['Tracer', 'Berlingo'], $page->filter('.sharing__vehicle b')->each(static fn ($name): string => $name->text()));
        self::assertCount(0, $page->filter('input[name="vehicles[]"][checked]'), 'nothing is chosen for the rider');
        self::assertSame([], $this->shared(), 'opening the address shares nothing');
        self::assertFalse($this->workshop()->hasClient($this->user('rider')));

        self::assertSame(['Sharing is saved.'], $this->share([$this->tracer]));
        self::assertSame(['Tracer'], $this->shared());

        $mechanic = $this->browserInEnglish('other-rider');
        $page = $mechanic->request('GET', $this->workshopPage());
        self::assertStringContainsString('Tracer', $page->filter('main')->text());
        self::assertStringNotContainsString('Berlingo', $page->filter('main')->text());
        $mechanic->click($page->selectLink('Tracer')->link());
        self::assertResponseIsSuccessful();
        $this->assertNotFound($mechanic, $this->vehiclePage($this->berlingo));
    }

    public function testTheWorkshopSeesTheBookAndNotWhatConcernsOnlyTheOwner(): void
    {
        $tracer = $this->reload(Bike::class, $this->tracer);
        $this->addService($tracer, 'today -40 days', 11000, [$this->entityManager()->find(Task::class, $this->tasks['Oil change'])]);
        $service = $this->onlyService();
        (function (): void { $this->comment = 'Torn gasket'; })->call($service);
        (function (): void { $this->comment = '10W40 semi-synthetic'; })->call($service->getTasksInOrder()[0]);
        $this->save($service);
        $this->addRefueling($this->reload(Bike::class, $this->tracer), 'today -1 day', 12100, 13.37);
        $this->addReminder($this->reload(Bike::class, $this->tracer), 'Insurance at Acme', 'today +3 days');
        $this->share([$this->tracer]);

        $mechanic = $this->browserInEnglish('other-rider');
        $page = $mechanic->request('GET', $this->vehiclePage($this->tracer))->filter('main');
        $text = $page->text();
        foreach (['Oil change (10W40 semi-synthetic)', 'Torn gasket', 'Home garage', '11,000 km', '12,100 km', 'Maker Tracer 900', 'Rider Tester', 'overdue'] as $seen) {
            self::assertStringContainsStringIgnoringCase($seen, $text);
        }
        foreach (['€', '13.37', 'Insurance', 'Acme', '1,000.00', 'example.test'] as $hidden) {
            self::assertStringNotContainsString($hidden, $text);
        }
        foreach (['/maintenance/', '/refueling', '/reminder', '/receipt', '/bike/'] as $way) {
            self::assertCount(0, $page->filter('a[href*="'.$way.'"]'), 'no way to '.$way);
        }
        self::assertStringNotContainsString('Insurance', $mechanic->request('GET', $this->workshopPage())->filter('main')->text());

        foreach ($this->pagesOf($service) as $url) {
            $this->assertNotFound($mechanic, $url);
        }
        foreach (['', '/services', '/details', '/book', '/edit'] as $end) {
            $mechanic->request('GET', '/dashboard/bike/'.$this->tracer.$end);
            self::assertContains($mechanic->getResponse()->getStatusCode(), [403, 404], 'the owner\'s page '.$end);
        }
    }

    public function testTheWorkshopRecordsAServiceAndTheBookSaysSo(): void
    {
        $this->share([$this->tracer]);
        $mechanic = $this->browserInEnglish('other-rider');
        $form = $mechanic->request('GET', $this->vehiclePage($this->tracer).'/service?task='.$this->tasks['Oil change']);
        self::assertStringContainsString('the service book of Rider Tester', $form->filter('form[name="maintenance"] .alert')->text());
        self::assertCount(0, $form->filter('[name="maintenance[workshop]"]'));
        self::assertStringNotContainsString('Only you', $form->filter('form[name="maintenance"]')->text());

        self::assertSame(['Service saved.'], $this->record($mechanic));
        self::assertStringContainsString('/maintenance/', $mechanic->getRequest()->getUri());

        $service = $this->onlyService();
        self::assertSame('Fast Fix', $service->getWorkshop()->getName());
        self::assertSame('Fast Fix', $service->getRecordedBy()->getName());
        self::assertSame('other-rider', $service->getCreatedBy()->getUsername());
        self::assertEqualsWithDelta(58.9, $service->getTotalCost(), 0.001);
        self::assertSame(11500, $this->reload(Bike::class, $this->tracer)->getOdometer());
        self::assertStringContainsString("58.90\u{A0}€", $mechanic->request('GET', $this->vehiclePage($this->tracer))->filter('main')->text());

        $rider = $this->browserInEnglish('rider');
        foreach (['/dashboard/maintenance/'.$service->getId(), '/dashboard/maintenance', '/dashboard/bike/'.$this->tracer.'/services', '/dashboard/bike/'.$this->tracer.'/book'] as $url) {
            $text = $rider->request('GET', $url)->filter('main')->text();
            self::assertResponseIsSuccessful($url);
            self::assertStringContainsString('recorded by the workshop', $text, $url);
            self::assertStringNotContainsString('changed by the owner', $text, $url);
        }
    }

    public function testASentWorkshopIsIgnoredAndARefusedFormStaysOnItsPage(): void
    {
        $this->share([$this->tracer]);
        $this->addService($this->reload(Bike::class, $this->tracer), 'today -40 days', 11000, []);
        $home = $this->onlyService()->getWorkshop();
        $mechanic = $this->browserInEnglish('other-rider');
        $this->record($mechanic, ['workshop' => (string) $home->getId()]);

        self::assertNull($this->entityManager()->getRepository(Maintenance::class)->findOneBy(['recordedBy' => $this->workshop]), 'a field that is not on the form is refused');
        self::assertFalse($mechanic->getResponse()->isRedirect());
        self::assertStringContainsString('/workshop/', $mechanic->getRequest()->getUri());
    }

    public function testTheWorkshopCorrectsWhatItRecordedAndNothingElse(): void
    {
        $this->addService($this->reload(Bike::class, $this->tracer), 'today -40 days', 11000, []);
        $theirs = $this->onlyService();
        $this->share([$this->tracer]);
        $mechanic = $this->browserInEnglish('other-rider');
        $this->record($mechanic);
        $own = $this->recorded();

        foreach ($this->pagesOf($theirs) as $url) {
            $this->assertNotFound($mechanic, $url);
        }
        $url = '/dashboard/maintenance/'.$own->getId();
        $token = $this->tokenFrom($mechanic, $url);
        $mechanic->request('POST', '/dashboard/maintenance/'.$theirs->getId().'/delete', ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);

        $page = $mechanic->request('GET', $url.'/edit');
        self::assertCount(0, $page->filter('[name="maintenance[workshop]"]'));
        self::assertCount(0, $page->filter('form[name="maintenance"] .alert-info'), 'the note is for the owner');
        $form = $page->filter('form[name="maintenance"]')->form();
        $form['maintenance[odometer]'] = '11600';
        $mechanic->submit($form);
        self::assertTrue($mechanic->getResponse()->isRedirect());
        $own = $this->reload(Maintenance::class, $own);
        self::assertSame(11600, $own->getOdometer());
        self::assertSame('Fast Fix', $own->getWorkshop()->getName());
        self::assertFalse($own->isChangedByOwner());

        $page = $mechanic->request('GET', $url);
        self::assertSame($this->vehiclePage($this->tracer), $page->filter('.entry__head a, .entry a')->first()->attr('href'), 'back to the vehicle in the workshop');
        $mechanic->submit($page->filter('form[action$="/delete"][data-confirm]')->last()->form());
        self::assertSame(['Service deleted.'], $this->flashes($mechanic));
        self::assertStringEndsWith($this->vehiclePage($this->tracer), $mechanic->getRequest()->getUri());
        self::assertSame((string) $theirs->getId(), (string) $this->onlyService()->getId());
    }

    public function testAServiceTheOwnerRecordedAtTheWorkshopStaysTheirs(): void
    {
        $this->share([$this->tracer]);
        $rider = $this->browserInEnglish('rider');
        $form = $rider->request('GET', '/dashboard/maintenance/new/'.$this->tracer)->filter('form[name="maintenance"]')->form();
        $form['maintenance[odometer]'] = '11500';
        $form['maintenance[unspecifiedCosts]'] = '77.70';
        $form['maintenance[workshop]']->select($this->workshop);
        $rider->submit($form);
        self::assertSame(['Service saved.'], $this->flashes($rider));
        $service = $this->onlyService();
        self::assertSame('Fast Fix', $service->getWorkshop()->getName(), 'a shared workshop can be chosen');
        self::assertNull($service->getRecordedBy());

        $mechanic = $this->browserInEnglish('other-rider');
        foreach ($this->pagesOf($service) as $url) {
            $this->assertNotFound($mechanic, $url);
        }
        $text = $mechanic->request('GET', $this->vehiclePage($this->tracer))->filter('main')->text();
        self::assertStringContainsString('11,500 km', $text);
        self::assertStringNotContainsString('77.70', $text);
        self::assertStringNotContainsString('recorded by the workshop', $text);
    }

    public function testReceiptsOfTheWorkshopAreSeenByItAndTheOwner(): void
    {
        $this->share([$this->tracer]);
        $mechanic = $this->browserInEnglish('other-rider');
        $this->record($mechanic, [], [$this->photo()]);
        $receipt = $this->entityManager()->getRepository(Receipt::class)->findOneBy([]);
        self::assertInstanceOf(Receipt::class, $receipt);

        $page = $mechanic->request('GET', '/dashboard/maintenance/'.$this->onlyService()->getId());
        $address = $page->filter('#receipts a[href*="/receipt/"]')->first()->attr('href');
        foreach (['other-rider' => 200, 'rider' => 200, 'admin' => 404] as $who => $status) {
            $client = $this->browserInEnglish($who);
            $client->request('GET', $address);
            self::assertSame($status, $client->getResponse()->getStatusCode(), $who);
        }

        $this->share([]);
        $this->assertNotFound($this->browserInEnglish('other-rider'), $address);
        $rider = $this->browserInEnglish('rider');
        $rider->request('GET', $address);
        self::assertResponseIsSuccessful();
    }

    public function testWhenSharingStopsTheBookIsClosedAndTheEntriesStay(): void
    {
        $this->addService($this->reload(Bike::class, $this->tracer), 'today -40 days', 11000, []);
        $this->share([$this->tracer]);
        $this->record($this->browserInEnglish('other-rider'));
        $own = $this->recorded();

        self::assertSame(['You now share no vehicle with this workshop.'], $this->share([]));
        self::assertSame([], $this->shared());

        $mechanic = $this->browserInEnglish('other-rider');
        $this->assertNotFound($mechanic, $this->vehiclePage($this->tracer));
        $this->assertNotFound($mechanic, $this->vehiclePage($this->tracer).'/service');
        foreach ($this->pagesOf($own) as $url) {
            $this->assertNotFound($mechanic, $url);
        }

        $page = $mechanic->request('GET', $this->workshopPage())->filter('main');
        self::assertStringContainsString('Other services at this workshop', $page->text());
        self::assertStringContainsString('11,500 km', $page->text());
        foreach (['11,000 km', '€', 'Home garage', 'Ordered the filter'] as $hidden) {
            self::assertStringNotContainsString($hidden, $page->text());
        }
        self::assertCount(0, $page->filter('a[href*="'.$this->tracer.'"], a[href*="/maintenance/"]'));

        $rider = $this->browserInEnglish('rider');
        $text = $rider->request('GET', '/dashboard/maintenance/'.$own->getId())->filter('main')->text();
        self::assertStringContainsString('recorded by the workshop', $text);
        self::assertStringContainsString('Ordered the filter', $text);
    }

    public function testTheOwnerHasTheLastWordAndTheBookSaysThatToo(): void
    {
        $this->share([$this->tracer]);
        $this->record($this->browserInEnglish('other-rider'));
        $url = '/dashboard/maintenance/'.$this->onlyService()->getId();

        $rider = $this->browserInEnglish('rider');
        $page = $rider->request('GET', $url.'/edit');
        self::assertStringContainsString('The workshop Fast Fix recorded this service', $page->filter('form[name="maintenance"] .alert-info')->text());
        $form = $page->filter('form[name="maintenance"]')->form();
        $form['maintenance[odometer]'] = '11450';
        $rider->submit($form);
        self::assertTrue($rider->getResponse()->isRedirect());

        $service = $this->onlyService();
        self::assertSame('Fast Fix', $service->getRecordedBy()->getName());
        self::assertSame('Fast Fix', $service->getWorkshop()->getName());
        foreach ([$url, '/dashboard/bike/'.$this->tracer.'/book'] as $page) {
            self::assertStringContainsString('recorded by the workshop, changed by the owner', $rider->request('GET', $page)->filter('main')->text());
        }
        $mechanic = $this->browserInEnglish('other-rider');
        self::assertStringContainsString('changed by the owner', $mechanic->request('GET', $this->vehiclePage($this->tracer))->filter('main')->text());

        $rider = $this->browserInEnglish('rider');
        $rider->request('POST', $url.'/delete', ['_token' => $this->tokenFrom($rider, $url)]);
        self::assertSame(['Service deleted.'], $this->flashes($rider));
    }

    public function testOnlyTheOwnerOfTheWorkshopActsForIt(): void
    {
        $this->share([$this->tracer]);
        $this->record($this->browserInEnglish('other-rider'));
        $service = $this->onlyService();

        foreach (['admin', 'rider'] as $who) {
            $client = $this->browserInEnglish($who);
            $this->assertNotFound($client, $this->vehiclePage($this->tracer));
            $this->assertNotFound($client, $this->vehiclePage($this->tracer).'/service');
            $this->assertNotFound($client, $this->workshopPage().'/edit');
        }
        $stranger = $this->browserInEnglish('admin');
        $this->assertNotFound($stranger, $this->workshopPage());
        foreach ($this->pagesOf($service) as $url) {
            $this->assertNotFound($stranger, $url);
        }

        $admin = $stranger->request('GET', str_replace('/dashboard/', '/admin/', $this->workshopPage()))->filter('main');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Tracer', $admin->text());
        self::assertCount(0, $admin->filter('a[href*="/vehicle/"], #invitation'));

        $guest = $this->browser(null);
        $guest->request('GET', $this->vehiclePage($this->tracer));
        self::assertStringContainsString('/login', (string) $guest->getResponse()->headers->get('Location'));
    }

    public function testNobodyCanShareAVehicleOfSomeoneElse(): void
    {
        $foreign = (string) $this->addBike('admin', null, 'Foreign')->getId();
        $this->share([$foreign, $this->tracer, 'nonsense']);

        self::assertSame(['Tracer'], $this->shared());
        $this->assertNotFound($this->browserInEnglish('other-rider'), $this->vehiclePage($foreign));
    }

    public function testChangingTheChoiceKeepsWhatIsStillShared(): void
    {
        $this->share([$this->tracer]);
        $before = $this->entityManager()->getRepository(VehicleShare::class)->findOneBy([])->getId()->toString();
        $rider = $this->browserInEnglish('rider');
        $page = $rider->request('GET', $this->workshopPage());
        self::assertSame([$this->tracer], $page->filter('input[name="vehicles[]"][checked]')->each(static fn ($box): string => $box->attr('value')));

        $token = $page->filter('.sharing input[name="_token"]')->attr('value');
        $rider->request('POST', $this->workshopPage().'/sharing', ['_token' => $token, 'vehicles' => [$this->tracer, $this->berlingo]]);
        self::assertSame(['Sharing is saved.'], $this->flashes($rider));
        self::assertSame(['Berlingo', 'Tracer'], $this->shared());
        self::assertNotNull($this->reload(VehicleShare::class, $before));

        $details = $rider->request('GET', '/dashboard/bike/'.$this->tracer.'/details')->filter('#sharing + .ledger');
        self::assertStringContainsString('Fast Fix', $details->text());
        self::assertStringContainsString('Shared since '.(new \DateTime())->format('j. n. Y'), $details->text());
    }

    public function testEitherSideCanEndIt(): void
    {
        $this->share([$this->tracer, $this->berlingo]);
        $mechanic = $this->browserInEnglish('other-rider');
        $mechanic->submit($mechanic->request('GET', $this->vehiclePage($this->berlingo))->filter('form[action$="/give-back"]')->form());
        self::assertSame(['The vehicle is no longer among yours.'], $this->flashes($mechanic));
        self::assertSame(['Tracer'], $this->shared());
        $this->assertNotFound($mechanic, $this->vehiclePage($this->berlingo));

        $rider = $this->browserInEnglish('rider');
        $rider->submit($rider->request('GET', $this->workshopPage())->filter('form[action$="/leave"]')->form());
        self::assertSame(['The workshop is removed from your list.'], $this->flashes($rider));
        self::assertSame([], $this->shared());
        $this->assertNotFound($rider, $this->workshopPage());
        $this->assertNotFound($this->browserInEnglish('other-rider'), $this->vehiclePage($this->tracer));
    }

    public function testAnAddressWorksUntilItIsReplacedOrTurnedOff(): void
    {
        $first = $this->invitation();
        $mechanic = $this->browserInEnglish('other-rider');
        $page = $mechanic->request('GET', $this->workshopPage());
        self::assertStringEndsWith($first, $page->filter('#invitation-link')->attr('value'));
        $mechanic->submit($page->selectButton('Make a new one')->form());
        self::assertSame(['The link is ready. If there was one before, it no longer works.'], $this->flashes($mechanic));
        $second = $this->invitation();
        self::assertNotSame($first, $second);

        $rider = $this->browserInEnglish('rider');
        $rider->request('GET', $first);
        self::assertSame(['This link no longer works. Ask the workshop for a new one.'], $this->flashes($rider));
        $rider->request('GET', $second);
        self::assertResponseIsSuccessful();
        $this->share([$this->tracer]);

        $mechanic = $this->browserInEnglish('other-rider');
        $mechanic->submit($mechanic->request('GET', $this->workshopPage())->selectButton('Turn off the link')->form());
        self::assertSame(['The link no longer works. Vehicles that are shared already stay shared.'], $this->flashes($mechanic));
        self::assertNull($this->workshop()->getInviteCode());
        self::assertSame(['Tracer'], $this->shared());
        $rider = $this->browserInEnglish('rider');
        $rider->request('POST', $second, ['_token' => 'x', 'vehicles' => [$this->berlingo]]);
        self::assertSame(['This link no longer works. Ask the workshop for a new one.'], $this->flashes($rider));
    }

    public function testAnAddressOfASwitchedOffAccountLeadsNowhere(): void
    {
        $this->entityManager()->getConnection()->executeStatement("UPDATE app_users SET is_active = 0 WHERE username = 'other-rider'");
        $rider = $this->browserInEnglish('rider');
        $rider->request('GET', $this->invitation());
        self::assertSame(['This link no longer works. Ask the workshop for a new one.'], $this->flashes($rider));
    }

    public function testTheOwnerOfTheWorkshopIsSentToItsPage(): void
    {
        $mechanic = $this->browserInEnglish('other-rider');
        $mechanic->request('GET', $this->invitation());
        self::assertSame(['This is the link of your own workshop. Send it to a client.'], $this->flashes($mechanic));
        $mechanic->request('POST', $this->workshopPage().'/sharing', ['vehicles' => []]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testWithoutTheTokenNothingChanges(): void
    {
        $this->share([$this->tracer]);
        $rider = $this->browserInEnglish('rider');
        foreach ([$this->workshopPage().'/sharing', $this->workshopPage().'/leave', $this->invitation()] as $url) {
            $rider->request('POST', $url, ['vehicles' => [$this->berlingo]]);
            self::assertResponseStatusCodeSame(403, $url);
        }
        $mechanic = $this->browserInEnglish('other-rider');
        $code = $this->invitation();
        foreach ([$this->workshopPage().'/invitation', $this->workshopPage().'/delete', $this->vehiclePage($this->tracer).'/give-back'] as $url) {
            $mechanic->request('POST', $url);
            self::assertResponseStatusCodeSame(403, $url);
        }
        self::assertSame(['Tracer'], $this->shared());
        self::assertSame($code, $this->invitation());
    }

    public function testTheBookOfASwitchedOffAccountIsClosed(): void
    {
        $this->share([$this->tracer]);
        $this->record($this->browserInEnglish('other-rider'));
        $service = $this->onlyService();
        $this->entityManager()->getConnection()->executeStatement("UPDATE app_users SET is_active = 0 WHERE username = 'rider'");

        $mechanic = $this->browserInEnglish('other-rider');
        $this->assertNotFound($mechanic, $this->vehiclePage($this->tracer));
        foreach ($this->pagesOf($service) as $url) {
            $this->assertNotFound($mechanic, $url);
        }
        self::assertCount(0, $mechanic->request('GET', $this->workshopPage())->filter('a[href*="/vehicle/"]'));
    }

    public function testASharedVehicleCanBeDeleted(): void
    {
        $this->share([$this->tracer, $this->berlingo]);
        $this->record($this->browserInEnglish('other-rider'));
        $rider = $this->browserInEnglish('rider');
        $form = $rider->request('GET', '/dashboard/bike/'.$this->tracer.'/delete')->filter('main form')->last()->form();
        $rider->submit($form);
        self::assertTrue($rider->getResponse()->isRedirect());

        self::assertNull($this->reload(Bike::class, $this->tracer));
        self::assertSame(['Berlingo'], $this->shared());
    }

    /**
     * @param list<string> $vehicles
     *
     * @return list<string> what the page says afterwards
     */
    private function share(array $vehicles): array
    {
        $rider = $this->browserInEnglish('rider');
        $token = $rider->request('GET', $this->invitation())->filter('.sharing input[name="_token"]')->attr('value');
        $rider->request('POST', $this->invitation(), ['_token' => $token, 'vehicles' => $vehicles]);

        return $this->flashes($rider);
    }

    /**
     * The workshop records an oil change on the Tracer.
     *
     * @param array<string, mixed> $more
     * @param list<UploadedFile>   $receipts
     *
     * @return list<string> what the page says afterwards, nothing when it was refused
     */
    private function record(KernelBrowser $mechanic, array $more = [], array $receipts = []): array
    {
        $form = $mechanic->request('GET', $this->vehiclePage($this->tracer).'/service')->filter('form[name="maintenance"]')->form();
        $values = $form->getPhpValues();
        $values['maintenance'] = $more + [
            'odometer' => '11500',
            'spentTime' => '1.5',
            'unspecifiedCosts' => '10',
            'comment' => 'Ordered the filter',
            'maintenanceTaskCommands' => [0 => ['task' => $this->tasks['Oil change'], 'cost' => '48.90']],
        ] + $values['maintenance'];
        $mechanic->request('POST', $form->getUri(), $values, $receipts === [] ? [] : ['maintenance' => ['receipts' => $receipts]]);

        return $mechanic->getResponse()->isRedirect() ? $this->flashes($mechanic) : [];
    }

    /**
     * @return list<string> every page of one service
     */
    private function pagesOf(Maintenance $service): array
    {
        return ['/dashboard/maintenance/'.$service->getId(), '/dashboard/maintenance/'.$service->getId().'/edit'];
    }

    private function assertNotFound(KernelBrowser $client, string $url): void
    {
        $client->request('GET', $url);
        self::assertSame(404, $client->getResponse()->getStatusCode(), $url);
    }

    private function workshop(): Workshop
    {
        return $this->reload(Workshop::class, $this->workshop);
    }

    private function workshopPage(): string
    {
        return '/dashboard/workshop/'.$this->workshop;
    }

    private function vehiclePage(string $bike): string
    {
        return $this->workshopPage().'/vehicle/'.$bike;
    }

    private function invitation(): string
    {
        return '/dashboard/workshop/join/'.$this->workshop()->getInviteCode();
    }

    /**
     * @return list<string> the names of the shared vehicles
     */
    private function shared(): array
    {
        $this->entityManager()->clear();
        $names = array_map(static fn (VehicleShare $share): string => $share->getBike()->getNickname(), $this->entityManager()->getRepository(VehicleShare::class)->findAll());
        sort($names);

        return $names;
    }

    private function onlyService(): Maintenance
    {
        $this->entityManager()->clear();
        $services = $this->entityManager()->getRepository(Maintenance::class)->findAll();
        self::assertCount(1, $services);

        return $services[0];
    }

    private function recorded(): Maintenance
    {
        $service = $this->entityManager()->getRepository(Maintenance::class)->findOneBy(['recordedBy' => $this->workshop]);
        self::assertInstanceOf(Maintenance::class, $service);

        return $service;
    }

    private function photo(): UploadedFile
    {
        $this->sent[] = $path = tempnam(sys_get_temp_dir(), 'bikelog-receipt');
        file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));

        return new UploadedFile($path, 'filter.png', null, null, true);
    }
}
