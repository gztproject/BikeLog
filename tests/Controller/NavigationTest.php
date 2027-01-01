<?php

namespace App\Tests\Controller;

use App\Entity\Workshop\CreateWorkshopCommand;
use App\Tests\Support\CatalogueWebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The menu is the same on every page: four places and a button to add a
 * refuelling. Everything that is needed less often is in the account menu.
 */
final class NavigationTest extends CatalogueWebTestCase
{
    public function testTheMenuHasFourPlacesAndEachOneOpens(): void
    {
        $this->addBike('rider', null);
        $client = $this->browserInEnglish('rider');
        $menu = $client->request('GET', '/dashboard')->filter('nav.app-nav');

        $places = $menu->filter('.app-nav__link')->each(static fn (Crawler $link): array => [trim($link->text()), $link->attr('href')]);
        self::assertSame([
            ['Home', '/dashboard'],
            ['Vehicles', '/dashboard/bike'],
            ['History', '/dashboard/refueling'],
            ['Reminders', '/dashboard/reminder'],
        ], $places);
        self::assertSame('/dashboard/refueling/new', $menu->filter('.app-nav__add')->attr('href'));

        foreach ([...$places, ['Add', '/dashboard/refueling/new']] as [$name, $url]) {
            $client->request('GET', $url);
            self::assertResponseIsSuccessful($name);
        }
    }

    public function testTheMenuShowsWhereOneIs(): void
    {
        $bike = $this->addBike('rider', null);
        $client = $this->browserInEnglish('rider');

        foreach ([
            '/dashboard' => ['Home'],
            '/dashboard/bike' => ['Vehicles'],
            '/dashboard/bike/'.$bike->getId() => ['Vehicles'],
            '/dashboard/refueling' => ['History'],
            '/dashboard/maintenance' => ['History'],
            '/dashboard/reminder/new' => ['Reminders'],
            '/dashboard/notifications' => [],
        ] as $url => $expected) {
            $current = $client->request('GET', $url)->filter('.app-nav [aria-current="page"]');
            self::assertSame($expected, $current->each(static fn (Crawler $link): string => trim($link->text())), $url);
        }
    }

    public function testTheHistoryHasTwoListsAndKeepsTheVehicleBetweenThem(): void
    {
        $bike = $this->addBike('rider', null);
        $client = $this->browserInEnglish('rider');

        $tabs = $client->request('GET', '/dashboard/refueling')->filter('.register__tab');
        self::assertSame(['/dashboard/refueling', '/dashboard/maintenance'], $tabs->each(static fn (Crawler $tab): string => $tab->attr('href')));
        self::assertSame('page', $tabs->eq(0)->attr('aria-current'));

        $tabs = $client->request('GET', '/dashboard/maintenance?bike='.$bike->getId())->filter('.register__tab');
        self::assertSame('/dashboard/refueling?bike='.$bike->getId(), $tabs->eq(0)->attr('href'));
        self::assertSame('page', $tabs->eq(1)->attr('aria-current'));
    }

    public function testAListOfAllVehiclesNamesTheVehicleInEveryRow(): void
    {
        $task = $this->addTask('Oil change');
        foreach (['Tracer' => 20000, 'Berlingo' => 90000] as $name => $odometer) {
            $bike = $this->addBike('rider', null, $name);
            $this->addRefueling($bike, '-5 days', $odometer);
            $this->addService($bike, '-3 days', $odometer + 10, [$task]);
        }
        $client = $this->browserInEnglish('rider');

        foreach (['/dashboard/refueling', '/dashboard/maintenance'] as $url) {
            $page = $client->request('GET', $url);
            $names = $page->filter('.fuel-log__vehicle, .service-log__vehicle')->each(static fn (Crawler $name): string => trim($name->text()));
            sort($names);
            self::assertSame(['Berlingo', 'Tracer'], $names, $url);
            self::assertCount($page->filter('thead th')->count(), $page->filter('tbody tr:not(.fuel-log__month):not(.service-log__year)')->first()->children(), $url);

            // One vehicle: its name is above the list, not in every row.
            $page = $client->request('GET', $url.'?bike='.$bike->getId());
            self::assertCount(0, $page->filter('.fuel-log__vehicle, .service-log__vehicle'), $url);
            self::assertCount($page->filter('thead th')->count(), $page->filter('tbody tr:not(.fuel-log__month):not(.service-log__year)')->first()->children(), $url);
        }
    }

    public function testOnAPageAboutAVehicleAddRefuelsThatVehicle(): void
    {
        $bike = $this->addBike('rider', null, 'Tracer');
        $this->addBike('rider', null, 'Berlingo');
        $client = $this->browserInEnglish('rider');

        foreach (['/dashboard/bike/'.$bike->getId(), '/dashboard/bike/'.$bike->getId().'/fuel', '/dashboard/refueling?bike='.$bike->getId(), '/dashboard/maintenance?bike='.$bike->getId()] as $url) {
            $page = $client->request('GET', $url);
            self::assertSame('/dashboard/refueling/new/'.$bike->getId(), $page->filter('.app-nav__add')->attr('href'), $url);
        }
        self::assertSame('/dashboard/refueling/new', $client->request('GET', '/dashboard/refueling')->filter('.app-nav__add')->attr('href'));
    }

    public function testTheAccountMenuListsEachWorkshopOnce(): void
    {
        $rider = $this->user('rider');
        $own = new CreateWorkshopCommand();
        $own->name = 'Own garage';
        $workshop = $rider->createWorkshop($own);
        // The owner can be a client too, and is then on both lists.
        $workshop->addClient($rider, $rider);
        $this->save($workshop);

        $menu = $this->browserInEnglish('rider')->request('GET', '/dashboard')->filter('.account-menu');
        $names = $menu->filter('a[href*="/workshop/"]')->each(static fn (Crawler $link): string => trim($link->text()));
        self::assertSame(['Own garage'], $names);
    }

    public function testWorkshopsAreInTheAccountMenuEvenBeforeThereIsOne(): void
    {
        $client = $this->browserInEnglish('rider');
        $link = $client->request('GET', '/dashboard')->filter('.account-menu a[href$="/workshop"]');
        self::assertSame('Add workshop', trim($link->text()));

        $client->click($link->link());
        self::assertResponseIsSuccessful();
    }

    public function testOnlyAnAdministratorSeesTheAdministration(): void
    {
        $rider = $this->browserInEnglish('rider')->request('GET', '/dashboard');
        self::assertCount(0, $rider->filter('.account-menu a[href^="/admin"]'));
        self::ensureKernelShutdown();

        $admin = $this->browserInEnglish('admin')->request('GET', '/dashboard');
        self::assertSame(
            ['/admin', '/admin/models', '/admin/catalogue', '/admin/service-plans', '/admin/user', '/admin/update'],
            $admin->filter('.account-menu a[href^="/admin"]')->each(static fn (Crawler $link): string => $link->attr('href'))
        );
    }

    public function testChangingTheLanguageStaysOnThePage(): void
    {
        $bike = $this->addBike('rider', null);
        $client = $this->browserInEnglish('rider');
        $page = $client->request('GET', '/dashboard/bike/'.$bike->getId());
        self::assertSame('English', trim($page->filter('.account-menu a[lang][aria-current]')->text()));

        $page = $client->click($page->filter('.account-menu a[lang="sl"]')->link());
        self::assertResponseIsSuccessful();
        self::assertSame('/dashboard/bike/'.$bike->getId(), parse_url($client->getRequest()->getUri(), PHP_URL_PATH));
        self::assertSame(['Domov', 'Vozila', 'Dnevnik', 'Opomniki'], $page->filter('.app-nav__link')->each(static fn (Crawler $link): string => trim($link->text())));
    }

    public function testSomeoneWhoIsNotSignedInHasNoMenuButCanChooseTheTheme(): void
    {
        $page = $this->browser(null)->request('GET', '/login');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('.app-nav'));
        self::assertCount(3, $page->filter('[data-theme-switcher] [data-theme-mode]'));
        self::assertCount(0, $page->filter('.account-menu a'));
    }
}
