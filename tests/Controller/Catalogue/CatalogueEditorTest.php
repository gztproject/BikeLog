<?php

namespace App\Tests\Controller\Catalogue;

use App\Entity\Component\Component;
use App\Entity\Task\Task;
use App\Tests\Support\CatalogueWebTestCase;
use Doctrine\Persistence\ObjectRepository;

/**
 * Parts and tasks are one list for all models, kept by an administrator.
 */
class CatalogueEditorTest extends CatalogueWebTestCase
{
    public function testOnlyAnAdministratorReachesTheCatalogue(): void
    {
        $chain = $this->addComponent('Chain');
        $task = $this->addTask('Lubricate chain', $chain);
        $pages = [
            ['GET', '/admin/catalogue'],
            ['GET', '/admin/catalogue/component/new'],
            ['GET', '/admin/catalogue/component/'.$chain->getId()],
            ['GET', '/admin/catalogue/task/new'],
            ['GET', '/admin/catalogue/task/'.$task->getId()],
            ['POST', '/admin/catalogue/import'],
            ['POST', '/admin/catalogue/task/'.$task->getId().'/delete'],
            ['POST', '/admin/catalogue/component/'.$chain->getId().'/delete'],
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
            self::assertStringContainsString('/login', (string) $visitor->getResponse()->headers->get('Location'));
        }

        self::assertNotNull($this->reload(Task::class, $task));
        self::assertNotNull($this->reload(Component::class, $chain));
        self::assertCount(1, $this->components()->findAll(), 'nothing was imported');
    }

    public function testAdministratorAddsAPartAndATaskAndSeesThemInBothLanguages(): void
    {
        $admin = $this->browser('admin');

        $crawler = $admin->request('GET', '/admin/catalogue/component/new?_locale=en');
        self::assertResponseIsSuccessful();
        $admin->submit($crawler->filter('form.service-plan-form')->form([
            'component[name]' => 'Drive  belt ',
            'component[translation_sl]' => 'Pogonski jermen',
        ]));
        self::assertSame(['Part saved.'], $this->flashes($admin));

        $belt = $this->components()->findOneBy(['name' => 'Drive belt']);
        self::assertInstanceOf(Component::class, $belt, 'stray spaces are tidied away');
        self::assertSame(['sl' => 'Pogonski jermen'], $belt->getTranslations());

        $crawler = $admin->request('GET', '/admin/catalogue/task/new?component='.$belt->getId());
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form.service-plan-form')->form();
        self::assertSame($belt->getId()->toString(), $form['task[component]']->getValue(), 'the part the button belonged to is preselected');
        $admin->submit($form, [
            'task[name]' => 'Check belt tension',
            'task[translation_sl]' => 'Preverjanje napetosti jermena',
            'task[description]' => 'With the rear wheel off the ground',
        ]);
        self::assertSame(['Task saved.'], $this->flashes($admin));

        $english = $admin->request('GET', '/admin/catalogue?_locale=en')->filter('.service-plan-groups')->text();
        self::assertStringContainsString('Drive belt', $english);
        self::assertStringContainsString('Check belt tension', $english);
        self::assertStringContainsString('With the rear wheel off the ground', $english);

        $slovenian = $admin->request('GET', '/admin/catalogue?_locale=sl')->filter('.service-plan-groups')->text();
        self::assertStringContainsString('Pogonski jermen', $slovenian);
        self::assertStringContainsString('Preverjanje napetosti jermena', $slovenian);
        $admin->request('GET', '/admin/catalogue?_locale=en');
    }

    public function testANameCanBeUsedOnlyOnce(): void
    {
        $chain = $this->addComponent('Chain');
        $this->addComponent('Belt');
        $this->addTask('Lubricate chain', $chain);
        $tension = $this->addTask('Check chain tension', $chain);
        $admin = $this->browser('admin');

        $crawler = $admin->request('GET', '/admin/catalogue/component/new?_locale=en');
        $crawler = $admin->submit($crawler->filter('form.service-plan-form')->form(['component[name]' => ' chain']));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('A part with this name already exists.', $crawler->filter('form.service-plan-form')->text());

        $crawler = $admin->request('GET', '/admin/catalogue/task/new');
        $crawler = $admin->submit($crawler->filter('form.service-plan-form')->form(['task[name]' => 'LUBRICATE CHAIN']));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('A task with this name already exists.', $crawler->filter('form.service-plan-form')->text());

        // Renaming one task to the name of another is refused too; saving it unchanged is not.
        $crawler = $admin->request('GET', '/admin/catalogue/task/'.$tension->getId());
        $crawler = $admin->submit($crawler->filter('form.service-plan-form')->form(['task[name]' => 'Lubricate chain']));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('A task with this name already exists.', $crawler->filter('form.service-plan-form')->text());

        $crawler = $admin->request('GET', '/admin/catalogue/task/'.$tension->getId());
        $admin->submit($crawler->filter('form.service-plan-form')->form(['task[translation_sl]' => 'Preverjanje napetosti verige']));
        self::assertSame(['Task saved.'], $this->flashes($admin));

        self::assertCount(2, $this->components()->findAll());
        self::assertCount(2, $this->tasks()->findAll());
        self::assertSame('Check chain tension', $this->reload(Task::class, $tension)->getName());
        self::assertSame('Preverjanje napetosti verige', $this->reload(Task::class, $tension)->getLocalizedName('sl'));
    }

    public function testATaskCanMoveToAnotherPart(): void
    {
        $gasket = $this->addComponent('Gasket');
        $battery = $this->addComponent('Battery');
        $task = $this->addTask('Replace battery', $gasket);
        $admin = $this->browser('admin');

        $crawler = $admin->request('GET', '/admin/catalogue/task/'.$task->getId().'?_locale=en');
        $admin->submit($crawler->filter('form.service-plan-form')->form(['task[component]' => $battery->getId()->toString()]));
        self::assertSame(['Task saved.'], $this->flashes($admin));

        self::assertSame('Battery', $this->reload(Task::class, $task)->getComponent()->getName());
    }

    public function testWhatIsInUseCannotBeDeleted(): void
    {
        $chain = $this->addComponent('Chain');
        $horn = $this->addComponent('Horn');
        $planned = $this->addTask('Lubricate chain', $chain);
        $logged = $this->addTask('Replace chain', $chain);
        $unused = $this->addTask('Polish chain', $chain);
        $model = $this->addModel('XV535');
        $this->addModelLine($model, $planned, 800);
        $this->addService($this->addBike('rider', $model), '2026-03-01', 12000, [$logged]);

        $admin = $this->browser('admin');
        $token = $this->tokenFrom($admin, '/admin/catalogue?_locale=en');

        $admin->request('POST', '/admin/catalogue/task/'.$planned->getId().'/delete', ['_token' => $token]);
        self::assertSame(['This task is used in a service plan or in the maintenance history and cannot be deleted.'], $this->flashes($admin));
        $admin->request('POST', '/admin/catalogue/task/'.$logged->getId().'/delete', ['_token' => $token]);
        self::assertSame(['This task is used in a service plan or in the maintenance history and cannot be deleted.'], $this->flashes($admin));
        $admin->request('POST', '/admin/catalogue/component/'.$chain->getId().'/delete', ['_token' => $token]);
        self::assertSame(['This part still has tasks and cannot be deleted.'], $this->flashes($admin));

        self::assertNotNull($this->reload(Task::class, $planned));
        self::assertNotNull($this->reload(Task::class, $logged));
        self::assertNotNull($this->reload(Component::class, $chain));

        $admin->request('POST', '/admin/catalogue/task/'.$unused->getId().'/delete', ['_token' => $token]);
        self::assertSame(['Task deleted.'], $this->flashes($admin));
        $admin->request('POST', '/admin/catalogue/component/'.$horn->getId().'/delete', ['_token' => $token]);
        self::assertSame(['Part deleted.'], $this->flashes($admin));

        self::assertNull($this->reload(Task::class, $unused));
        self::assertNull($this->reload(Component::class, $horn));
    }

    public function testChangesNeedTheTokenOfThePage(): void
    {
        $horn = $this->addComponent('Horn');
        $task = $this->addTask('Polish horn', $horn);
        $admin = $this->browser('admin');

        foreach (['/admin/catalogue/import', '/admin/catalogue/task/'.$task->getId().'/delete', '/admin/catalogue/component/'.$horn->getId().'/delete'] as $url) {
            $admin->request('POST', $url, ['_token' => 'not-the-token']);
            self::assertSame(403, $admin->getResponse()->getStatusCode(), $url);
        }

        self::assertNotNull($this->reload(Task::class, $task));
        self::assertCount(1, $this->components()->findAll());
    }

    public function testStandardPartsAndTasksAreAddedOnceAndNeverOverwriteWhatIsThere(): void
    {
        // Typed in by hand before, under another capitalisation and without a translation.
        $own = $this->addComponent('engine OIL');
        $this->addTask('Replace engine oil', $own);
        $admin = $this->browser('admin');
        $token = $this->tokenFrom($admin, '/admin/catalogue?_locale=en');

        $admin->request('POST', '/admin/catalogue/import', ['_token' => $token]);
        $flashes = $this->flashes($admin);
        self::assertCount(1, $flashes);
        self::assertStringContainsString('Added 18 parts and 21 tasks', $flashes[0]);

        self::assertCount(19, $this->components()->findAll());
        self::assertCount(22, $this->tasks()->findAll());

        $oil = $this->reload(Component::class, $own);
        self::assertSame('engine OIL', $oil->getName(), 'the name typed in by hand is kept');
        self::assertSame('engine_oil', $oil->getCode());
        self::assertSame('Motorno olje', $oil->getLocalizedName('sl'), 'only the missing translation is filled in');
        self::assertSame('Belt', $this->tasks()->findOneBy(['code' => 'check_belt_tension'])->getComponent()->getName());
        self::assertSame('replace_engine_oil', $this->tasks()->findOneBy(['name' => 'Replace engine oil'])->getCode());

        // Renamed afterwards, the standard one and the one typed in by hand: a
        // second import must not bring the standard names back, nor add them again.
        foreach (['cable_bowdens' => 'Cables', 'engine_oil' => 'Oil'] as $code => $newName) {
            $crawler = $admin->request('GET', '/admin/catalogue/component/'.$this->components()->findOneBy(['code' => $code])->getId());
            $admin->submit($crawler->filter('form.service-plan-form')->form(['component[name]' => $newName]));
            self::assertSame(['Part saved.'], $this->flashes($admin));
        }

        $admin->request('POST', '/admin/catalogue/import', ['_token' => $token]);
        self::assertSame(['The standard parts and tasks are all here already.'], $this->flashes($admin));
        self::assertCount(19, $this->components()->findAll());
        self::assertCount(22, $this->tasks()->findAll());
        self::assertSame('Cables', $this->components()->findOneBy(['code' => 'cable_bowdens'])->getName());
        self::assertSame('Oil', $this->components()->findOneBy(['code' => 'engine_oil'])->getName());
    }

    private function components(): ObjectRepository
    {
        $this->entityManager()->clear();

        return $this->entityManager()->getRepository(Component::class);
    }

    private function tasks(): ObjectRepository
    {
        $this->entityManager()->clear();

        return $this->entityManager()->getRepository(Task::class);
    }
}
