<?php

namespace App\Tests\Controller\Maintenance;

use App\Entity\Bike\Bike;
use App\Entity\Maintenance\Maintenance;
use App\Entity\MaintenanceTask\MaintenanceTask;
use App\Entity\Task\Task;
use App\Tests\Support\CatalogueWebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A service is written down by ticking what was done. What is due comes first,
 * and only what was paid for needs a price.
 */
class ServiceFormTest extends CatalogueWebTestCase
{
    private Bike $bike;

    /** @var array<string, Task> */
    private array $tasks = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Bought at 10,000 km two months ago. The plan has six tasks; the chain and the oil are due.
        $model = $this->addModel('Tracer');
        foreach (['Oil change' => 500, 'Chain' => 200, 'Air filter' => 20000, 'Spark plugs' => 30000, 'Brake fluid' => 40000, 'Coolant' => 50000] as $name => $distance) {
            $this->tasks[$name] = $this->addTask($name);
            $this->addModelLine($model, $this->tasks[$name], $distance);
        }
        $this->tasks['Tyres'] = $this->addTask('Tyres');
        $this->bike = $this->addBike('rider', $model, 'Tracer');
        $this->addService($this->bike, 'today -40 days', 10000, [$this->tasks['Tyres']]);
        $this->addRefueling($this->bike, 'today -5 days', 10900);
    }

    public function testTheMostUrgentTasksAreInSightAndTheRestIsBehindAFold(): void
    {
        $form = $this->form();

        $behind = $this->names($form->filter('.fold')->first()->filter('.job input[type="checkbox"]'));
        $inSight = $this->names($form->filter('.ledger[data-jobs] > .job input[type="checkbox"]'));
        self::assertSame(['Chain', 'Oil change'], array_slice($inSight, 0, 2));
        self::assertCount(4, $inSight);
        self::assertCount(2, $behind);
        self::assertStringContainsString('overdue by 700 km', $form->filter('.job')->first()->text());
        self::assertCount(0, $form->filter('input[data-job][checked]'), 'nothing is said to be done');

        // Every task has a place of its own in the form, and what is not ticked is not sent.
        $places = $form->filter('.job input[type="checkbox"]')->each(static fn (Crawler $box): string => (string) $box->attr('name'));
        self::assertSame($places, array_unique($places));
        self::assertArrayNotHasKey('maintenanceTaskCommands', $form->form()->getPhpValues()['maintenance']);
    }

    public function testWhatIsTickedIsSavedAndAPriceMayBeLeftOut(): void
    {
        $form = $this->form();
        $values = $form->form()->getPhpValues();
        $values['maintenance'] = [
            'odometer' => '10950',
            'workshop' => (string) $form->filter('select[name="maintenance[workshop]"] option[value!=""]')->attr('value'),
            'spentTime' => '',
            'unspecifiedCosts' => '',
            'maintenanceTaskCommands' => [
                0 => ['task' => (string) $this->tasks['Chain']->getId(), 'cost' => ''],
                1 => ['task' => (string) $this->tasks['Oil change']->getId(), 'cost' => '48.90'],
                // Chosen from the list of all tasks: it is not in the plan.
                6 => ['task' => (string) $this->tasks['Tyres']->getId(), 'cost' => '210'],
            ],
        ] + $values['maintenance'];
        $client = $this->getClientOfTheForm();
        $client->request('POST', $form->form()->getUri(), $values);

        self::assertSame(['Service saved.'], $this->flashes($client));
        $saved = $this->entityManager()->getRepository(Maintenance::class)->findOneBy(['odometer' => 10950]);
        self::assertInstanceOf(Maintenance::class, $saved);
        $costs = [];
        foreach ($saved->getMaintenanceTasks() as $done) {
            $costs[$done->getTask()->getName()] = (float) $done->getCost();
        }
        ksort($costs);
        self::assertSame(['Chain' => 0.0, 'Oil change' => 48.9, 'Tyres' => 210.0], $costs);
        self::assertEqualsWithDelta(258.9, $saved->getTotalCost(), 0.001);
        self::assertSame((new \DateTime('today'))->format('Y-m-d'), $saved->getDate()->format('Y-m-d'), 'today, unless another day is chosen');
    }

    public function testARefusedFormKeepsWhatWasFilledIn(): void
    {
        $form = $this->form();
        $values = $form->form()->getPhpValues();
        $values['maintenance']['odometer'] = '9000';
        $values['maintenance']['maintenanceTaskCommands'] = [
            1 => ['task' => (string) $this->tasks['Oil change']->getId(), 'cost' => '48.90'],
            6 => ['task' => '', 'cost' => '5'],
        ];
        $client = $this->getClientOfTheForm();
        $again = $client->request('POST', $form->form()->getUri(), $values);
        self::assertResponseIsSuccessful();

        self::assertSame(['Oil change'], $this->names($again->filter('input[data-job][checked]')));
        self::assertSame('48.90', $again->filter('input[data-job][checked]')->closest('.job')->filter('[data-cost]')->attr('value'));
        self::assertCount(1, $again->filter('.field--wrong [name="maintenance[odometer]"]'));
        // The row without a task is still there, and says what it lacks.
        self::assertStringContainsString('Choose', $again->filter('.job--other .form-error-list')->text());
        self::assertCount(1, $this->entityManager()->getRepository(Maintenance::class)->findAll());
    }

    public function testWhatWasDoneBeforeOutsideThePlanCanBeTickedToo(): void
    {
        $this->addService($this->bike, 'today -4 days', 10920, [$this->tasks['Tyres'], $this->tasks['Oil change']]);

        $before = $this->form()->filter('.fold')->last();

        self::assertSame('Done before on this vehicle (1)', $before->filter('.fold__head')->text());
        self::assertNull($before->attr('open'), 'the plan comes first');
        self::assertSame(['Tyres'], $this->names($before->filter('input[data-job]')), 'what is in the plan is not there twice');
        $day = (new \DateTime('today -4 days'))->format('j. n. Y');
        self::assertSame("last on $day, on average every 920 km", $before->filter('.job__last')->text());

        // On a vehicle without a plan that is all there is to tick, so it is open.
        $berlingo = $this->addBike('rider', null, 'Berlingo');
        $this->addService($berlingo, 'today -20 days', 10500, [$this->entityManager()->find(Task::class, $this->tasks['Tyres']->getId())]);
        $this->addRefueling($berlingo, 'today -2 days', 11700);
        $before = $this->form($berlingo)->filter('.fold');
        self::assertCount(1, $before);
        self::assertNotNull($before->attr('open'));
        self::assertStringEndsWith(', 1,200 km ago', $before->filter('.job__last')->text());
    }

    public function testANoteAndAJobInWordsOfItsOwnAreSavedAndShown(): void
    {
        $form = $this->form();
        $values = $form->form()->getPhpValues();
        $values['maintenance']['odometer'] = '10950';
        $values['maintenance']['workshop'] = (string) $form->filter('select[name="maintenance[workshop]"] option[value!=""]')->attr('value');
        $values['maintenance']['maintenanceTaskCommands'] = [
            6 => ['task' => (string) $this->tasks['Tyres']->getId(), 'cost' => '210', 'comment' => "  Avon  Cobra\n140/90-15 "],
            7 => ['task' => '', 'cost' => '25', 'comment' => 'Welded <exhaust>'],
        ];
        $client = $this->getClientOfTheForm();
        $client->request('POST', $form->form()->getUri(), $values);
        self::assertSame(['Service saved.'], $this->flashes($client));

        $saved = $this->entityManager()->getRepository(Maintenance::class)->findOneBy(['odometer' => 10950]);
        $jobs = [];
        foreach ($saved->getMaintenanceTasks() as $done) {
            $jobs[$done->getDescription('en')] = [$done->getTask()?->getName(), $done->getNote(), $done->getCost()];
        }
        ksort($jobs);
        self::assertSame(['Tyres' => ['Tyres', 'Avon Cobra 140/90-15', 210.0], 'Welded <exhaust>' => [null, '', 25.0]], $jobs);
        self::assertSame(235.0, $saved->getTotalCost());

        $bike = '/dashboard/bike/'.$this->bike->getId();
        foreach ([
            '/dashboard/maintenance/'.$saved->getId() => ['.bill', 'Avon Cobra 140/90-15'],
            '/dashboard/maintenance' => ['.service-log__tasks', 'Tyres (Avon Cobra 140/90-15)'],
            $bike.'/services' => ['.service-log__tasks', 'Tyres (Avon Cobra 140/90-15)'],
            $bike.'/book' => ['.logbook__table', 'Tyres (Avon Cobra 140/90-15)'],
            // Short lists only say what was done.
            $bike => ['.stamps', null],
            '/dashboard' => ['.log-line__what', null],
        ] as $url => [$place, $note]) {
            $text = $client->request('GET', $url)->filter($place)->text();
            self::assertResponseIsSuccessful($url);
            self::assertStringContainsString('Tyres', $text, $url);
            self::assertStringContainsString('Welded <exhaust>', $text, $url);
            null === $note ? self::assertStringNotContainsString('Avon', $text, $url) : self::assertStringContainsString($note, $text, $url);
        }

        // A comma in the words must not look like the next job.
        $inWords = $this->entityManager()->getRepository(MaintenanceTask::class)->findOneBy(['comment' => 'Welded <exhaust>']);
        (new \ReflectionProperty($inWords, 'comment'))->setValue($inWords, 'Carburettors, 1/8 turn left');
        $this->entityManager()->flush();
        $text = $client->request('GET', $bike.'/services')->filter('.service-log__tasks')->text();
        self::assertStringContainsString('; ', $text);
        self::assertStringNotContainsString('), Carburettors', $text);
        $inWords = $this->entityManager()->find(MaintenanceTask::class, $inWords->getId());
        (new \ReflectionProperty($inWords, 'comment'))->setValue($inWords, 'Welded <exhaust>');
        $this->entityManager()->flush();

        // A book without the notes still says what was done.
        $text = $client->request('GET', $bike.'/book?chosen=1')->filter('.logbook__table')->text();
        self::assertStringContainsString('Welded <exhaust>', $text);
        self::assertStringNotContainsString('Avon', $text);
    }

    public function testAJobInWordsOfItsOwnStaysOnARefusedForm(): void
    {
        $form = $this->form();
        $values = $form->form()->getPhpValues();
        $values['maintenance']['odometer'] = '9000';
        $values['maintenance']['maintenanceTaskCommands'] = [
            6 => ['task' => '', 'cost' => '25', 'comment' => 'Welded exhaust'],
            7 => ['task' => (string) $this->tasks['Tyres']->getId(), 'cost' => '', 'comment' => str_repeat('a', 2049)],
        ];
        $again = $this->getClientOfTheForm()->request('POST', $form->form()->getUri(), $values);
        self::assertResponseIsSuccessful();

        $other = $again->filter('.job--other');
        self::assertSame('Welded exhaust', $other->filter('[data-note]')->attr('value'));
        self::assertCount(0, $other->filter('.form-error-list'), 'it needs no task');
        self::assertSame('The note is too long.', trim($again->filter('input[data-job][checked]')->closest('.job')->filter('.form-error-list')->text()));
    }

    private ?\Symfony\Bundle\FrameworkBundle\KernelBrowser $client = null;

    private function getClientOfTheForm(): \Symfony\Bundle\FrameworkBundle\KernelBrowser
    {
        self::assertNotNull($this->client);

        return $this->client;
    }

    private function form(?Bike $bike = null): Crawler
    {
        $this->client = $this->browserInEnglish('rider');
        $page = $this->client->request('GET', '/dashboard/maintenance/new/'.($bike ?? $this->bike)->getId());
        self::assertResponseIsSuccessful();

        return $page->filter('form[name="maintenance"]');
    }

    /**
     * @return list<string>
     */
    private function names(Crawler $boxes): array
    {
        return $boxes->each(static fn (Crawler $box): string => $box->closest('.job')->filter('b')->text());
    }
}
