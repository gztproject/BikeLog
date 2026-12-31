<?php

namespace App\Tests\Controller\Maintenance;

use App\Entity\Bike\Bike;
use App\Entity\Maintenance\Maintenance;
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

        $behind = $this->names($form->filter('.fold .job input[type="checkbox"]'));
        $inSight = array_values(array_diff($this->names($form->filter('.job input[type="checkbox"]')), $behind));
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

    private ?\Symfony\Bundle\FrameworkBundle\KernelBrowser $client = null;

    private function getClientOfTheForm(): \Symfony\Bundle\FrameworkBundle\KernelBrowser
    {
        self::assertNotNull($this->client);

        return $this->client;
    }

    private function form(): Crawler
    {
        $this->client = $this->browserInEnglish('rider');
        $page = $this->client->request('GET', '/dashboard/maintenance/new/'.$this->bike->getId());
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
