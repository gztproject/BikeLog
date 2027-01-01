<?php

namespace App\Tests\Controller\ServicePlan;

use App\Entity\Manufacturer\Manufacturer;
use App\Entity\Model\Model;
use App\Entity\ServicePlan\PlanLine;
use App\Entity\Task\Task;
use App\Tests\Support\CatalogueWebTestCase;

/**
 * A model's service plan says how often each task is due. An administrator
 * keeps it, and can start a new model from a template or from another model.
 */
class ModelPlanEditorTest extends CatalogueWebTestCase
{
    public function testOnlyAnAdministratorReachesTheModelPlans(): void
    {
        $model = $this->addModel('XV535');
        $line = $this->addModelLine($model, $this->addTask('Replace engine oil'), 6000);
        $base = '/admin/model/'.$model->getId().'/service-plan';
        $pages = [
            ['GET', '/admin/models'],
            ['GET', '/admin/service-plans'],
            ['GET', '/admin/model/new'],
            ['GET', $base],
            ['POST', $base.'/line'],
            ['POST', $base.'/line/'.$line->getId()],
            ['POST', $base.'/line/'.$line->getId().'/delete'],
            ['POST', $base.'/fill'],
        ];

        $rider = $this->browser('rider');
        foreach ($pages as [$method, $url]) {
            $rider->request($method, $url);
            self::assertSame(403, $rider->getResponse()->getStatusCode(), "$method $url as a rider");
        }

        $visitor = $this->browser(null);
        foreach ($pages as [$method, $url]) {
            $visitor->request($method, $url);
            self::assertTrue($visitor->getResponse()->isRedirect(), "$method $url signed out");
        }

        self::assertSame(6000, $this->reload(PlanLine::class, $line)->getDistance());
    }

    public function testAdministratorAddsChangesAndRemovesALine(): void
    {
        $model = $this->addModel('XV535');
        $oil = $this->addTask('Replace engine oil', $this->addComponent('Engine oil'));
        $chain = $this->addTask('Lubricate chain', $this->addComponent('Chain'));
        $base = '/admin/model/'.$model->getId().'/service-plan';

        $admin = $this->browser('admin');
        $crawler = $admin->request('GET', $base.'?_locale=en');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('This plan has no tasks yet.', $crawler->filter('.model-plan')->text());
        $token = $crawler->filter('input[name="_token"]')->first()->attr('value');

        $admin->request('POST', $base.'/line', ['_token' => $token, 'task' => $oil->getId()->toString(), 'distance' => '6 000', 'months' => '12', 'notes' => '10W-40']);
        self::assertSame(['Task added to the plan.'], $this->flashes($admin));
        $admin->request('POST', $base.'/line', ['_token' => $token, 'task' => $chain->getId()->toString(), 'distance' => '800', 'months' => '']);
        self::assertSame(['Task added to the plan.'], $this->flashes($admin));

        // Not a second time, not without an interval, and not for a task that does not exist.
        $admin->request('POST', $base.'/line', ['_token' => $token, 'task' => $oil->getId()->toString(), 'distance' => '9000']);
        self::assertSame(['This task is already in the plan.'], $this->flashes($admin));
        $admin->request('POST', $base.'/line', ['_token' => $token, 'task' => '00000000-0000-6000-8000-000000000000', 'distance' => '9000']);
        self::assertSame(['Select a task.'], $this->flashes($admin));

        $model = $this->reload(Model::class, $model);
        self::assertCount(2, $model->getPlanLines());
        $oilLine = $model->getPlanLineFor($this->reload(Task::class, $oil));
        self::assertSame([6000, 12, '10W-40'], [$oilLine->getDistance(), $oilLine->getMonths(), $oilLine->getNotes()]);

        $lineUrl = $base.'/line/'.$oilLine->getId();
        foreach ([
            ['', '', 'Enter kilometres, months, or both.'],
            ['abc', '', 'An interval must be a whole number greater than zero.'],
            ['-5', '', 'An interval must be a whole number greater than zero.'],
            ['6000.5', '', 'An interval must be a whole number greater than zero.'],
            ['99999999', '', 'That interval is too long.'],
            ['', '5000', 'That interval is too long.'],
        ] as [$distance, $months, $message]) {
            $admin->request('POST', $lineUrl, ['_token' => $token, 'distance' => $distance, 'months' => $months]);
            self::assertSame([$message], $this->flashes($admin), "distance \"$distance\", months \"$months\"");
        }
        $oilLine = $this->reload(PlanLine::class, $oilLine);
        self::assertSame([6000, 12, '10W-40'], [$oilLine->getDistance(), $oilLine->getMonths(), $oilLine->getNotes()], 'a refused change leaves the line as it was');

        $admin->request('POST', $lineUrl, ['_token' => $token, 'distance' => '8000', 'months' => '', 'notes' => '']);
        self::assertSame(['Plan line saved.'], $this->flashes($admin));
        $oilLine = $this->reload(PlanLine::class, $oilLine);
        self::assertSame([8000, null, ''], [$oilLine->getDistance(), $oilLine->getMonths(), $oilLine->getNotes()]);

        $page = $admin->request('GET', $base)->filter('.model-plan')->text();
        self::assertStringContainsString('Replace engine oil', $page);
        self::assertStringContainsString('Lubricate chain', $page);

        $admin->request('POST', $lineUrl.'/delete', ['_token' => $token]);
        self::assertSame(['Task removed from the plan.'], $this->flashes($admin));
        self::assertNull($this->reload(PlanLine::class, $oilLine));
        self::assertCount(1, $this->reload(Model::class, $model)->getPlanLines());
        self::assertNotNull($this->reload(Task::class, $oil), 'the task itself stays in the catalogue');
    }

    public function testALineOfAnotherModelCannotBeChangedThroughThisOne(): void
    {
        $first = $this->addModel('XV535');
        $second = $this->addModel('XV1700');
        $line = $this->addModelLine($second, $this->addTask('Replace engine oil'), 8000);
        $admin = $this->browser('admin');
        $token = $this->tokenFrom($admin, '/admin/model/'.$first->getId().'/service-plan?_locale=en');

        $admin->request('POST', '/admin/model/'.$first->getId().'/service-plan/line/'.$line->getId(), ['_token' => $token, 'distance' => '1']);
        self::assertSame(404, $admin->getResponse()->getStatusCode());
        $admin->request('POST', '/admin/model/'.$first->getId().'/service-plan/line/'.$line->getId().'/delete', ['_token' => $token]);
        self::assertSame(404, $admin->getResponse()->getStatusCode());
        $admin->request('POST', '/admin/model/'.$second->getId().'/service-plan/line/'.$line->getId(), ['_token' => 'not-the-token', 'distance' => '1']);
        self::assertSame(403, $admin->getResponse()->getStatusCode());

        self::assertSame(8000, $this->reload(PlanLine::class, $line)->getDistance());
    }

    public function testANewModelStartsFromATemplate(): void
    {
        $admin = $this->browser('admin');
        $crawler = $admin->request('GET', '/admin/model/new?_locale=en');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Motorcycle with chain drive', $crawler->filter('#new_model_planSource')->text());

        $admin->submit($crawler->filter('form.model-form')->form([
            'new_model[manufacturerName]' => 'Suzuki',
            'new_model[name]' => 'SV650',
            'new_model[alterName]' => '',
            'new_model[yearFrom]' => '1999',
            'new_model[yearTo]' => '2002',
            'new_model[fuelTankSize]' => '16',
            'new_model[planSource]' => 'template:chain',
        ]));
        $flashes = $this->flashes($admin);
        self::assertContains('Model added.', $flashes);
        self::assertContains("The intervals are typical values, not this model's. Check them against the owner's manual.", $flashes);

        $model = $this->entityManager()->getRepository(Model::class)->findOneBy(['name' => 'SV650']);
        self::assertInstanceOf(Model::class, $model);
        self::assertSame('Suzuki', $model->getManufacturer()->getName());
        self::assertSame(1999, $model->getYearFrom());

        $plan = [];
        foreach ($model->getPlanLines() as $line) {
            $plan[$line->getTask()->getCode()] = [$line->getDistance(), $line->getMonths()];
        }
        self::assertCount(11, $plan);
        self::assertSame([6000, 12], $plan['replace_engine_oil']);
        self::assertSame([800, null], $plan['lubricate_chain']);
        self::assertArrayNotHasKey('check_belt_tension', $plan, 'a chain bike has no belt to check');
        self::assertSame('Chain', $this->entityManager()->getRepository(Task::class)->findOneBy(['code' => 'lubricate_chain'])->getComponent()->getName());
    }

    public function testANewModelCanCopyThePlanOfAnotherModelAndReuseItsManufacturer(): void
    {
        $source = $this->addModel('XV535', 'Yamaha');
        $this->addModelLine($source, $this->addTask('Replace engine oil'), 6000, 12);
        $this->addModelLine($source, $this->addTask('Replace secondary drive oil'), 24000);

        $admin = $this->browser('admin');
        $crawler = $admin->request('GET', '/admin/model/new?_locale=en');
        $admin->submit($crawler->filter('form.model-form')->form([
            'new_model[manufacturer]' => $source->getManufacturer()->getId()->toString(),
            'new_model[name]' => 'XV750',
            'new_model[planSource]' => 'model:'.$source->getId(),
        ]));
        self::assertContains('Model added.', $this->flashes($admin));

        $copy = $this->entityManager()->getRepository(Model::class)->findOneBy(['name' => 'XV750']);
        self::assertInstanceOf(Model::class, $copy);
        self::assertCount(1, $this->entityManager()->getRepository(Manufacturer::class)->findAll(), 'no second Yamaha');
        $plan = [];
        foreach ($copy->getPlanLines() as $line) {
            $plan[$line->getTask()->getName()] = [$line->getDistance(), $line->getMonths()];
        }
        ksort($plan);
        self::assertSame(['Replace engine oil' => [6000, 12], 'Replace secondary drive oil' => [24000, null]], $plan);

        // The copy is its own plan: changing it leaves the source alone.
        $token = $this->tokenFrom($admin, '/admin/model/'.$copy->getId().'/service-plan');
        $line = $copy->getPlanLines()->first();
        $admin->request('POST', '/admin/model/'.$copy->getId().'/service-plan/line/'.$line->getId().'/delete', ['_token' => $token]);
        self::assertCount(1, $this->reload(Model::class, $copy)->getPlanLines());
        self::assertCount(2, $this->reload(Model::class, $source)->getPlanLines());
    }

    public function testANewModelNeedsAManufacturerAndAName(): void
    {
        $admin = $this->browser('admin');
        $crawler = $admin->request('GET', '/admin/model/new?_locale=en');

        $crawler = $admin->submit($crawler->filter('form.model-form')->form([
            'new_model[name]' => 'SV650',
            'new_model[yearFrom]' => '2005',
            'new_model[yearTo]' => '1999',
        ]));
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form.model-form')->text();
        self::assertStringContainsString('Choose a manufacturer or enter the name of a new one.', $form);
        self::assertStringContainsString('The last year cannot be before the first.', $form);
        self::assertCount(0, $this->entityManager()->getRepository(Model::class)->findAll());
    }

    public function testFillingAPlanAddsOnlyWhatIsMissing(): void
    {
        $model = $this->addModel('XV535');
        $admin = $this->browser('admin');
        $base = '/admin/model/'.$model->getId().'/service-plan';
        $token = $this->tokenFrom($admin, $base.'?_locale=en');

        $admin->request('POST', $base.'/fill', ['_token' => $token, 'source' => 'template:shaft']);
        self::assertContains('The missing tasks were added to the plan.', $this->flashes($admin));
        $model = $this->reload(Model::class, $model);
        $count = count($model->getPlanLines());
        self::assertGreaterThan(5, $count);

        // The owner's manual says 5,000 km for this one.
        $oil = $this->entityManager()->getRepository(Task::class)->findOneBy(['code' => 'replace_engine_oil']);
        $oilLine = $model->getPlanLineFor($oil);
        $admin->request('POST', $base.'/line/'.$oilLine->getId(), ['_token' => $token, 'distance' => '5000', 'months' => '12']);
        self::assertSame(['Plan line saved.'], $this->flashes($admin));

        $admin->request('POST', $base.'/fill', ['_token' => $token, 'source' => 'template:shaft']);
        self::assertSame(['This plan already has all of those tasks.'], $this->flashes($admin));
        $admin->request('POST', $base.'/fill', ['_token' => $token, 'source' => 'template:chain']);
        self::assertContains('The missing tasks were added to the plan.', $this->flashes($admin));
        $admin->request('POST', $base.'/fill', ['_token' => $token, 'source' => 'template:nonsense']);
        self::assertSame(['Select a template or a model to take the tasks from.'], $this->flashes($admin));

        $model = $this->reload(Model::class, $model);
        self::assertGreaterThan($count, count($model->getPlanLines()), 'the chain tasks came on top');
        self::assertSame(5000, $model->getPlanLineFor($this->reload(Task::class, $oil))->getDistance(), 'a line that was already there keeps its interval');
        self::assertCount(count($model->getPlanLines()), array_unique(array_map(static fn (PlanLine $line): string => (string) $line->getTask()->getId(), $model->getPlanLines()->toArray())), 'no task twice');
    }

    public function testAllModelsAreListedByMakeAndANewCarGetsAPlanForCars(): void
    {
        $admin = $this->browserInEnglish('admin');
        $page = $admin->request('GET', '/admin/models');
        self::assertStringContainsString('There are no models yet.', $page->filter('main')->text());

        $virago = $this->addModel('XV535', 'Yamaha');
        $this->addModelLine($virago, $this->addTask('Lubricate chain'), 800);
        $this->addBike('rider', $virago);
        $this->addBike('other-rider', $virago);
        $this->addModel('CB500', 'Honda');

        $form = $admin->click($admin->request('GET', '/admin/models')->selectLink('Add model')->link())->filter('form.model-form')->form([
            'new_model[manufacturerName]' => 'Škoda',
            'new_model[name]' => 'Fabia',
            'new_model[yearFrom]' => '2018',
            'new_model[planSource]' => 'template:car',
        ]);
        $admin->submit($form);
        self::assertResponseRedirects();
        $plan = $admin->followRedirect()->filter('.model-plan')->text();
        self::assertStringContainsString('Replace engine oil', $plan);
        self::assertStringNotContainsString('hain', $plan, 'nothing that only a motorcycle has');

        $page = $admin->request('GET', '/admin/models');
        self::assertSame(['Honda', 'Yamaha', 'Škoda'], $page->filter('main h2')->each(static fn ($make): string => $make->text()));
        self::assertSame([
            'CB500 2020–2026, 600 ccm, no service plan, no vehicles',
            'XV535 2020–2026, 600 ccm, 1 task in the plan, 2 vehicles',
            'Fabia 2018, 6 tasks in the plan, no vehicles',
        ], $page->filter('.leads')->each(static fn ($row): string => trim(preg_replace('/\s+/', ' ', $row->text()))));
        self::assertStringEndsWith('/admin/model/'.$virago->getId().'/service-plan', $page->selectLink('XV535')->link()->getUri());
    }

    public function testAnAdministratorCanAddAModelThatIsMissingWhenAddingAVehicle(): void
    {
        $links = [];
        foreach (['admin', 'rider'] as $username) {
            $links[$username] = $this->browserInEnglish($username)->request('GET', '/dashboard/bike/new')->filter('main a[href="/admin/model/new"]')->count();
            self::assertResponseIsSuccessful();
        }
        self::assertSame(['admin' => 1, 'rider' => 0], $links);
    }

    public function testTheListOfPlansOpensTheFirstModelOrOffersToAddOne(): void
    {
        $admin = $this->browser('admin');
        $admin->request('GET', '/admin/service-plans');
        self::assertResponseRedirects('/admin/model/new');

        $model = $this->addModel('XV535');
        $admin->request('GET', '/admin/service-plans');
        self::assertResponseRedirects('/admin/model/'.$model->getId().'/service-plan');
    }
}
