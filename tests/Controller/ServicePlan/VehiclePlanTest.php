<?php

namespace App\Tests\Controller\ServicePlan;

use App\Entity\Bike\Bike;
use App\Entity\Model\Model;
use App\Entity\Task\Task;
use App\Tests\Support\CatalogueWebTestCase;

/**
 * A vehicle follows the plan of its model. Its owner can change a line for
 * that one vehicle, switch off what it does not have, add tasks of its own,
 * or take the model away and keep the vehicle for its fuel log only.
 */
class VehiclePlanTest extends CatalogueWebTestCase
{
    public function testOwnerChangesALineSwitchesOneOffAndGoesBackToTheModel(): void
    {
        [$model, $oil, $chain] = $this->modelWithOilAndChain();
        $bike = $this->addBike('rider', $model);
        $other = $this->addBike('other-rider', $model);
        $base = '/dashboard/bike/'.$bike->getId();

        $rider = $this->browser('rider');
        $crawler = $rider->request('GET', $base.'/service-plan?_locale=en');
        self::assertResponseIsSuccessful();
        $tasks = $crawler->filter('.plan .fold__head > b')->each(static fn ($name): string => $name->text());
        self::assertEqualsCanonicalizing(['Lubricate chain', 'Replace engine oil'], $tasks);
        self::assertSame($rider->request('GET', $base)->filter('.due-row__what')->each(static fn ($name): string => $name->text()), $tasks, 'the same order as on the overview');
        $plan = $crawler->filter('.plan')->text();
        self::assertStringContainsString('Every 6,000 km or 12 months', $plan);
        self::assertStringContainsString('Due at 16,000 km', $plan);
        self::assertStringContainsString('800 km left', $plan);
        self::assertStringNotContainsString('Set for this vehicle', $plan, 'nothing is marked while it only follows the model');
        $token = $crawler->filter('input[name="_token"]')->first()->attr('value');

        // A shorter oil interval for this one.
        $rider->request('POST', $base.'/service-plan/task/'.$oil->getId(), ['_token' => $token, 'action' => 'save', 'distance' => '4000', 'months' => '12']);
        self::assertSame(['Saved for this vehicle.'], $this->flashes($rider));
        // It has no chain.
        $rider->request('POST', $base.'/service-plan/task/'.$chain->getId(), ['_token' => $token, 'action' => 'disable']);
        self::assertSame(['That task is no longer followed on this vehicle.'], $this->flashes($rider));

        self::assertSame(['Replace engine oil' => [4000, 12, 'bike']], $this->followed($bike));
        self::assertSame(
            ['Lubricate chain' => [800, null, 'model'], 'Replace engine oil' => [6000, 12, 'model']],
            $this->followed($other),
            'another vehicle of the model is not affected'
        );
        self::assertSame(6000, $this->reload(Model::class, $model)->getPlanLineFor($this->reload(Task::class, $oil))->getDistance());

        $crawler = $rider->request('GET', $base.'/service-plan')->filter('.plan');
        self::assertSame(['Replace engine oil'], $crawler->filter('.fold__head > b')->each(static fn ($name): string => $name->text()));
        self::assertSame(['Lubricate chain'], $crawler->filter('.plan__off > span')->each(static fn ($name): string => $name->text()));
        $plan = $crawler->text();
        self::assertStringContainsString('Every 4,000 km or 12 months', $plan);
        self::assertStringContainsString('Due at 14,000 km', $plan);
        self::assertStringContainsString('Set for this vehicle', $plan);
        self::assertStringContainsString('Model: 6,000 km or 12 months', $plan);
        self::assertStringContainsString('Not followed on this vehicle', $plan);

        // A refused change keeps what was there.
        $rider->request('POST', $base.'/service-plan/task/'.$oil->getId(), ['_token' => $token, 'action' => 'save', 'distance' => '', 'months' => '']);
        self::assertSame(['Enter kilometres, months, or both.'], $this->flashes($rider));
        self::assertSame(['Replace engine oil' => [4000, 12, 'bike']], $this->followed($bike));

        // Back to what the model says, for both.
        $rider->request('POST', $base.'/service-plan/task/'.$oil->getId(), ['_token' => $token, 'action' => 'reset']);
        self::assertSame(["This vehicle follows the model's plan for that task again."], $this->flashes($rider));
        $rider->request('POST', $base.'/service-plan/task/'.$chain->getId(), ['_token' => $token, 'action' => 'reset']);
        self::assertSame(["This vehicle follows the model's plan for that task again."], $this->flashes($rider));
        self::assertSame(['Lubricate chain' => [800, null, 'model'], 'Replace engine oil' => [6000, 12, 'model']], $this->followed($bike));
        self::assertCount(0, $this->reload(Bike::class, $bike)->getPlanLines());
    }

    public function testWhatWasDoneOutsideThePlanCanBeAddedAsOftenAsItWasNeeded(): void
    {
        [$model, $oil] = $this->modelWithOilAndChain();
        $tyre = $this->addTask('Replace front tyre');
        $fork = $this->addTask('Replace fork oil');
        $bike = $this->addBike('rider', $model);
        $this->addService($bike, 'today -50 days', 10000, [$tyre, $oil]);
        $this->addService($bike, 'today -30 days', 23430, [$tyre, $fork]);
        $this->addService($bike, 'today -10 days', 36180, [$tyre]);
        $base = '/dashboard/bike/'.$bike->getId();

        $rider = $this->browser('rider');
        $forms = $rider->request('GET', $base.'/service-plan?_locale=en')->filter('form[action$="/service-plan/line"]');
        self::assertSame(['Replace front tyre', 'Replace fork oil'], array_slice($forms->each(static fn ($form): string => $form->closest('.fold')->filter('.fold__head > b')->text()), 0, 2), 'what is done most comes first');
        self::assertStringContainsString('on average every 13,090 km', $forms->first()->closest('.fold')->filter('.fold__more')->text());
        self::assertSame('13000', $forms->first()->filter('input[name="distance"]')->attr('value'));
        self::assertSame('', $forms->eq(1)->filter('input[name="distance"]')->attr('value'));
        self::assertStringContainsString('only once', $forms->eq(1)->text());

        $rider->submit($forms->first()->form());
        self::assertSame(['Saved for this vehicle.'], $this->flashes($rider));
        self::assertSame([13000, null, 'bike'], $this->followed($bike)['Replace front tyre']);
        $forms = $rider->request('GET', $base.'/service-plan')->filter('form[action$="/service-plan/line"] input[type="hidden"][name="task"]');
        self::assertSame([(string) $fork->getId()], $forms->each(static fn ($field): string => $field->attr('value')), 'what is in the plan is not offered again');
    }

    public function testOwnerAddsAndRemovesATaskOfTheVehiclesOwn(): void
    {
        [$model, $oil] = $this->modelWithOilAndChain();
        $tires = $this->addTask('Check tire pressure');
        $bike = $this->addBike('rider', $model);
        $base = '/dashboard/bike/'.$bike->getId();
        $rider = $this->browser('rider');
        $token = $this->tokenFrom($rider, $base.'/service-plan?_locale=en');

        $rider->request('POST', $base.'/service-plan/line', ['_token' => $token, 'task' => $tires->getId()->toString(), 'distance' => '', 'months' => '1', 'notes' => '2.5 bar front']);
        self::assertSame(['Saved for this vehicle.'], $this->flashes($rider));
        self::assertSame([null, 1, 'bike'], $this->followed($bike)['Check tire pressure']);

        // Adding a task the model already has changes it for this vehicle.
        $rider->request('POST', $base.'/service-plan/line', ['_token' => $token, 'task' => $oil->getId()->toString(), 'distance' => '5000']);
        self::assertSame(['Saved for this vehicle.'], $this->flashes($rider));
        self::assertSame([5000, null, 'bike'], $this->followed($bike)['Replace engine oil']);

        $rider->request('POST', $base.'/service-plan/line', ['_token' => $token, 'task' => '', 'distance' => '5000']);
        self::assertSame(['Select a task.'], $this->flashes($rider));

        $rider->request('POST', $base.'/service-plan/task/'.$tires->getId(), ['_token' => $token, 'action' => 'reset']);
        self::assertSame(['Task removed from the plan.'], $this->flashes($rider));
        self::assertArrayNotHasKey('Check tire pressure', $this->followed($bike));
        self::assertNotNull($this->reload(Task::class, $tires));
    }

    public function testAVehicleBelongsToItsOwner(): void
    {
        [$model, $oil] = $this->modelWithOilAndChain();
        $bike = $this->addBike('rider', $model);
        $own = $this->addBike('other-rider', $model);
        $base = '/dashboard/bike/'.$bike->getId();

        $stranger = $this->browser('other-rider');
        $token = $this->tokenFrom($stranger, '/dashboard/bike/'.$own->getId().'/service-plan');
        foreach ([
            ['GET', $base.'/service-plan', []],
            ['POST', $base.'/service-plan/task/'.$oil->getId(), ['action' => 'disable']],
            ['POST', $base.'/service-plan/line', ['task' => $oil->getId()->toString(), 'distance' => '1']],
            ['POST', $base.'/vehicle', ['kind' => 'car', 'model' => '']],
        ] as [$method, $url, $fields]) {
            $stranger->request($method, $url, $fields + ['_token' => $token]);
            self::assertSame(403, $stranger->getResponse()->getStatusCode(), "$method $url as another rider");
        }

        $owner = $this->browser('rider');
        $owner->request('POST', $base.'/vehicle', ['_token' => 'not-the-token', 'kind' => 'car', 'model' => '']);
        self::assertSame(403, $owner->getResponse()->getStatusCode());

        $bike = $this->reload(Bike::class, $bike);
        self::assertCount(0, $bike->getPlanLines());
        self::assertSame(Bike::KIND_MOTORCYCLE, $bike->getKind());
        self::assertNotNull($bike->getModel());
    }

    public function testAVehicleCanBecomeACarWithoutAModelAndEveryPageStillOpens(): void
    {
        [$model, $oil] = $this->modelWithOilAndChain();
        $bike = $this->addBike('rider', $model, '');
        $this->addService($bike, '2026-03-01', 12000, [$oil]);
        $nameFromModel = $bike->getName();
        $base = '/dashboard/bike/'.$bike->getId();

        $rider = $this->browser('rider');
        $token = $this->tokenFrom($rider, $base.'/service-plan?_locale=en');

        $rider->request('POST', $base.'/vehicle', ['_token' => $token, 'kind' => 'boat', 'model' => '']);
        self::assertSame(['Choose the kind of vehicle.'], $this->flashes($rider));
        $rider->request('POST', $base.'/vehicle', ['_token' => $token, 'kind' => 'car', 'model' => '00000000-0000-6000-8000-000000000000']);
        self::assertSame(['That model does not exist.'], $this->flashes($rider));
        self::assertNotNull($this->reload(Bike::class, $bike)->getModel());

        $rider->request('POST', $base.'/vehicle', ['_token' => $token, 'kind' => 'car', 'model' => '']);
        self::assertSame(['Vehicle saved.'], $this->flashes($rider));

        $car = $this->reload(Bike::class, $bike);
        self::assertNull($car->getModel());
        self::assertSame(Bike::KIND_CAR, $car->getKind());
        self::assertSame($nameFromModel, $car->getName(), 'it keeps the name it was shown under');
        self::assertSame([], $car->getServiceStatuses());

        foreach ([
            $base, $base.'/fuel', $base.'/services', $base.'/service-plan', $base.'/details', '/dashboard/bike', '/dashboard', '/dashboard/maintenance', '/dashboard/refueling',
            '/dashboard/maintenance/new/'.$bike->getId(), '/dashboard/refueling/new/'.$bike->getId(),
        ] as $url) {
            $crawler = $rider->request('GET', $url);
            self::assertResponseIsSuccessful($url);
        }

        $plan = $rider->request('GET', $base.'/service-plan')->filter('.plan')->text();
        self::assertStringContainsString('This vehicle has no model, so it has no service plan.', $plan);
        self::assertStringContainsString('No model', $rider->request('GET', $base.'/details')->filter('.facts')->text());
        foreach ([$base => '.stamps', $base.'/services' => '.service-log'] as $url => $list) {
            self::assertStringContainsString('Replace engine oil', $rider->request('GET', $url)->filter($list)->text(), 'the oil change it had stays in its history');
        }

        // And back onto a model.
        $rider->request('POST', $base.'/vehicle', ['_token' => $token, 'kind' => 'motorcycle', 'model' => $model->getId()->toString()]);
        self::assertSame(['Vehicle saved.'], $this->flashes($rider));
        self::assertCount(2, $this->reload(Bike::class, $bike)->getServiceStatuses());
    }

    public function testANewVehicleCanBeACarWithoutAModelButNotWithoutAName(): void
    {
        $this->modelWithOilAndChain();
        $rider = $this->browser('rider');
        $crawler = $rider->request('GET', '/dashboard/bike/new?_locale=en');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="bike"]')->form();
        $fields = [
            'bike[kind]' => 'car',
            'bike[model]' => '',
            'bike[purchaseDate]' => '01. 03. 2020',
            'bike[purchasePrice]' => '5000',
            'bike[purchaseOdometer]' => '120000',
            'bike[year]' => '2012',
            'bike[vin]' => '',
            'bike[fuelTanksize]' => '60',
        ];

        $crawler = $rider->submit($form, $fields + ['bike[nickname]' => '']);
        self::assertLessThan(500, $rider->getResponse()->getStatusCode());
        self::assertFalse($rider->getResponse()->isRedirect());
        self::assertStringContainsString('Give the vehicle a nickname, or choose its model.', $crawler->filter('form[name="bike"]')->text());
        self::assertCount(0, $this->entityManager()->getRepository(Bike::class)->findAll());

        $rider->submit($crawler->filter('form[name="bike"]')->form(), $fields + ['bike[nickname]' => 'Family car']);
        self::assertTrue($rider->getResponse()->isRedirect(), (string) $rider->getResponse()->getStatusCode());

        $cars = $this->entityManager()->getRepository(Bike::class)->findAll();
        self::assertCount(1, $cars);
        self::assertSame(['Family car', Bike::KIND_CAR, null], [$cars[0]->getName(), $cars[0]->getKind(), $cars[0]->getModel()]);
        self::assertSame(60.0, $cars[0]->getFuelTankSize());

        $rider->followRedirect();
        self::assertResponseIsSuccessful();
    }

    public function testMaintenanceFormOffersEveryTaskGroupedByPartInTheReadersLanguage(): void
    {
        [$model] = $this->modelWithOilAndChain();
        $this->addTask('Replace battery', $this->addComponent('Battery', ['sl' => 'Akumulator']), ['sl' => 'Menjava akumulatorja']);
        $this->addTask('Miscellaneous');
        $bike = $this->addBike('rider', $model);
        $this->addService($bike, '2026-03-01', 12000, []);
        $rider = $this->browser('rider');

        $page = $rider->request('GET', '/dashboard/maintenance/new/'.$bike->getId().'?_locale=sl')->html();
        // The task list of a new entry is the template the page copies for every row.
        $prototype = html_entity_decode(html_entity_decode($page));
        self::assertStringContainsString('<optgroup label="Akumulator">', $prototype);
        self::assertStringContainsString('Menjava akumulatorja', $prototype, 'a task the model plan does not have can be logged too');
        self::assertStringContainsString('<optgroup label="Splošna opravila">', $prototype);
        self::assertStringContainsString('Replace engine oil', $prototype, 'without a translation the name is shown as it is');

        $rider->request('GET', '/dashboard/maintenance/new/'.$bike->getId().'?_locale=en');
    }

    /**
     * @return array{Model, Task, Task}
     */
    private function modelWithOilAndChain(): array
    {
        $model = $this->addModel('XV535');
        $oil = $this->addTask('Replace engine oil', $this->addComponent('Engine oil'));
        $chain = $this->addTask('Lubricate chain', $this->addComponent('Chain'));
        $this->addModelLine($model, $oil, 6000, 12);
        $this->addModelLine($model, $chain, 800);

        return [$model, $oil, $chain];
    }

    /**
     * @return array<string, array{?int, ?int, string}> the followed tasks of a vehicle: name => [km, months, source]
     */
    private function followed(Bike $bike): array
    {
        $plan = [];
        foreach ($this->reload(Bike::class, $bike)->getServiceStatuses() as $status) {
            $plan[$status['task']->getName()] = [$status['distance'], $status['months'], $status['source']];
        }
        ksort($plan);

        return $plan;
    }
}
