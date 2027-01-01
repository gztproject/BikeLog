<?php

namespace App\Tests\Controller;

use App\Bike\VehicleColour;
use App\Entity\Bike\Bike;
use App\Tests\Support\CatalogueWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * BikeLog as an app on a phone, with a shortcut that opens the refuelling
 * form of each vehicle.
 */
final class PhoneTest extends CatalogueWebTestCase
{
    public function testEveryPageSaysItCanBeInstalled(): void
    {
        $client = $this->browserInEnglish('rider');
        foreach (['/dashboard', '/dashboard/refueling', '/dashboard/phone'] as $url) {
            $this->assertLinksTo($client->request('GET', $url), '/manifest', 'BikeLog', '/img/app/icon-180.png');
        }

        $this->assertLinksTo($this->browser(null)->request('GET', '/login'), '/manifest', 'BikeLog', '/img/app/icon-180.png');
    }

    public function testTheAppOpensOnHomeInItsOwnWindow(): void
    {
        $client = $this->browserInEnglish('rider');
        $manifest = $this->manifest($client, '/manifest');

        self::assertSame('/dashboard', $manifest['id']);
        self::assertSame('/dashboard', $manifest['start_url']);
        self::assertSame('/', $manifest['scope']);
        self::assertSame('standalone', $manifest['display']);
        self::assertSame('BikeLog', $manifest['name']);
        self::assertSame('en', $manifest['lang']);
        // It names the vehicles of one rider.
        self::assertStringContainsString('private', (string) $client->getResponse()->headers->get('Cache-Control'));
        $this->assertIconsExist($manifest['icons'], ['192x192', '512x512']);
    }

    public function testEachVehicleHasAShortcutToItsOwnForm(): void
    {
        $tracer = $this->addBike('rider', null, 'Tracer');
        $berlingo = $this->addBike('rider', null, 'Črna "Berta"');
        $this->addBike('other-rider', null, 'Not mine');

        $client = $this->browserInEnglish('rider');
        $shortcuts = $this->manifest($client, '/manifest')['shortcuts'];

        self::assertSame(['Refuel: Tracer', 'Refuel: Črna "Berta"'], array_column($shortcuts, 'name'));
        self::assertSame(['Tracer', 'Črna "Berta"'], array_column($shortcuts, 'short_name'));
        foreach ([$tracer, $berlingo] as $number => $bike) {
            self::assertSame('/dashboard/refueling/new/'.$bike->getId(), $shortcuts[$number]['url']);
            self::assertStringContainsString('/refuel-'.$bike->getColour().'-', $shortcuts[$number]['icons'][0]['src']);
            $this->assertIconsExist($shortcuts[$number]['icons'], ['96x96', '192x192']);

            $chosen = $client->request('GET', $shortcuts[$number]['url'])->filter('.pump input[name$="[bike]"]:checked, .pump select[name$="[bike]"] option[selected]');
            self::assertSame((string) $bike->getId(), $chosen->attr('value'));
        }
    }

    public function testSignedOutTheShortcutIsTheFormItself(): void
    {
        $this->addBike('rider', null, 'Tracer');
        $client = $this->browser(null);
        $shortcuts = $this->manifest($client, '/manifest')['shortcuts'];

        self::assertSame(['/dashboard/refueling/new'], array_column($shortcuts, 'url'));
        self::assertStringNotContainsString('Tracer', (string) $client->getResponse()->getContent());
    }

    /**
     * Android lists three. A shortcut that is already on a home screen has to stay the same vehicle.
     */
    public function testWithMoreVehiclesTheThreeThatAreUsedComeFirstInAFixedOrder(): void
    {
        $bikes = [];
        foreach (['First', 'Second', 'Third', 'Fourth', 'Fifth'] as $name) {
            $bikes[$name] = $this->addBike('rider', null, $name);
        }
        // Third was used a lot, but long ago.
        foreach (['-700 days', '-690 days', '-680 days', '-670 days'] as $number => $day) {
            $this->addRefueling($bikes['Third'], $day, 10100 + 100 * $number);
        }
        $this->addRefueling($bikes['Second'], '-20 days', 10100);
        foreach (['-30 days', '-20 days', '-10 days'] as $number => $day) {
            $this->addRefueling($bikes['Fifth'], $day, 10100 + 100 * $number);
        }
        $this->addRefueling($bikes['Fourth'], '-15 days', 10100);
        $this->addRefueling($bikes['Fourth'], '-5 days', 10200);

        $client = $this->browserInEnglish('rider');
        self::assertSame(['Second', 'Fourth', 'Fifth', 'First', 'Third'], array_column($this->manifest($client, '/manifest')['shortcuts'], 'short_name'));

        $page = $client->request('GET', '/dashboard/phone');
        self::assertStringContainsString('Android lists three: Second, Fourth, Fifth.', $page->filter('#main')->text());

        // One more refuelling of a vehicle that is listed already moves nothing.
        $this->addRefueling($bikes['Second'], '-1 day', 10200);
        $this->addRefueling($bikes['Second'], 'today', 10300);
        self::assertSame(['Second', 'Fourth', 'Fifth', 'First', 'Third'], array_column($this->manifest($client, '/manifest')['shortcuts'], 'short_name'));
    }

    public function testTheFormOfAVehicleGoesOntoAHomeScreenAsThatVehicle(): void
    {
        $bike = $this->addBike('rider', null, 'Tracer');
        $form = '/dashboard/refueling/new/'.$bike->getId();
        $client = $this->browserInEnglish('rider');

        $this->assertLinksTo($client->request('GET', $form), '/manifest/refueling/'.$bike->getId(), 'Tracer', '/img/app/refuel-'.$bike->getColour().'-180.png');
        $manifest = $this->manifest($client, '/manifest/refueling/'.$bike->getId());
        self::assertSame($form, $manifest['id']);
        self::assertSame($form, $manifest['start_url']);
        self::assertSame('/', $manifest['scope']);
        self::assertSame('browser', $manifest['display']);
        self::assertSame('Refuel: Tracer', $manifest['name']);
        self::assertSame('Tracer', $manifest['short_name']);
        $this->assertIconsExist($manifest['icons'], ['192x192', '512x512']);

        // The form that is not about one vehicle is the app.
        $this->assertLinksTo($client->request('GET', '/dashboard/refueling/new'), '/manifest', 'BikeLog', '/img/app/icon-180.png');
    }

    public function testAVehicleIsNotNamedToAnyoneElse(): void
    {
        $url = '/manifest/refueling/'.$this->addBike('rider', null, 'Tracer')->getId();

        foreach (['other-rider', 'admin', null] as $username) {
            $client = $this->browser($username);
            $client->request('GET', $url);
            self::assertResponseStatusCodeSame(404, (string) $username);
        }
    }

    public function testThePageExplainsBothPhonesAndListsTheVehicles(): void
    {
        $bike = $this->addBike('rider', null, 'Tracer');
        $client = $this->browserInEnglish('rider');
        $page = $client->request('GET', '/dashboard')->filter('.account-menu a[href="/dashboard/phone"]');
        self::assertSame('On your phone', trim($page->text()));

        $page = $client->click($page->link());
        self::assertResponseIsSuccessful();
        self::assertCount(2, $page->filter('[data-platform="android"]'));
        self::assertCount(2, $page->filter('[data-platform="iphone"]'));
        self::assertSame(['/dashboard/refueling/new/'.$bike->getId()], $page->filter('#main .leads__open')->each(static fn (Crawler $link): string => $link->attr('href')));
        self::assertStringNotContainsString('Android lists three', $page->filter('#main')->text());
        // The tick is called what it is called on the sign-in page.
        self::assertStringContainsString('"Stay signed in on this device"', $page->filter('#main')->text());
        self::assertStringContainsString('Stay signed in on this device', $this->browser(null)->request('GET', '/login?_locale=en')->filter('.sign-in')->text());
    }

    public function testThePageWorksWithoutAVehicleAndNotSignedOut(): void
    {
        $page = $this->browserInEnglish('rider')->request('GET', '/dashboard/phone');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('#main .leads'));

        $this->browser(null)->request('GET', '/dashboard/phone');
        self::assertResponseRedirects('/login');
    }

    public function testThereIsAnIconForEveryColour(): void
    {
        foreach (array_keys(VehicleColour::HEX) as $colour) {
            foreach ([96, 180, 192, 512] as $size) {
                self::assertSame([$size, $size], array_slice((array) getimagesize($this->publicFile("/img/app/refuel-$colour-$size.png")), 0, 2));
            }
        }
    }

    private function assertLinksTo(Crawler $page, string $manifest, string $title, string $icon): void
    {
        $link = $page->filter('link[rel="manifest"]');
        self::assertCount(1, $link);
        self::assertSame($manifest, $link->attr('href'));
        // Without the cookies the server would not know whose vehicles to name.
        self::assertSame('use-credentials', $link->attr('crossorigin'));
        self::assertSame($title, $page->filter('meta[name="apple-mobile-web-app-title"]')->attr('content'));
        self::assertSame($icon, $page->filter('link[rel="apple-touch-icon"]')->attr('href'));
        self::assertFileExists($this->publicFile($icon));
        self::assertSame('/sw.js', $page->filter('html')->attr('data-service-worker'));
    }

    private function assertIconsExist(array $icons, array $sizes): void
    {
        self::assertSame($sizes, array_column($icons, 'sizes'));
        foreach ($icons as $icon) {
            [$width, $height] = (array) getimagesize($this->publicFile($icon['src']));
            self::assertSame($icon['sizes'], $width.'x'.$height);
        }
    }

    private function publicFile(string $url): string
    {
        return dirname(__DIR__, 2).'/public'.$url;
    }

    private function manifest(KernelBrowser $client, string $url): array
    {
        $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/manifest+json');

        return json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
