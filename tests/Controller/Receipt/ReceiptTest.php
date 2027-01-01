<?php

namespace App\Tests\Controller\Receipt;

use App\Entity\Bike\Bike;
use App\Entity\Maintenance\Maintenance;
use App\Entity\Receipt\Receipt;
use App\Receipt\ReceiptStore;
use App\Tests\Support\CatalogueWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Receipts of a service: kept where only the owner of the vehicle gets to them.
 */
class ReceiptTest extends CatalogueWebTestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";

    /** @var string[] */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->enforceForeignKeys();
        parent::setUp();
        $this->emptyFolder();
    }

    protected function tearDown(): void
    {
        $this->emptyFolder();
        array_map('unlink', array_filter($this->sent, 'is_file'));
        parent::tearDown();
    }

    public function testTheFolderIsNotServedByTheWebServer(): void
    {
        $project = static::getContainer()->getParameter('kernel.project_dir');
        $setting = file_get_contents($project.'/config/services.yaml');

        self::assertMatchesRegularExpression("~receipts_directory: '%kernel\.project_dir%/(?!public/)~", $setting);
        self::assertStringStartsWith(static::getContainer()->getParameter('kernel.cache_dir'), $this->folder(), 'Tests do not touch the receipts of an install.');
        self::assertStringContainsString("\n/data/\n", file_get_contents($project.'/.gitignore'));
    }

    public function testReceiptsAreKeptWithANewService(): void
    {
        $bike = $this->bikeWithService();
        $rider = $this->browserInEnglish('rider');

        $form = $rider->request('GET', '/dashboard/maintenance/new/'.$bike->getId())->filter('form[name="maintenance"]')->form();
        $form['maintenance[unspecifiedCosts]'] = '12,50';
        $form['maintenance[odometer]'] = '11500';
        $form['maintenance[comment]'] = '  Ordered the part myself ';
        $values = $form->getPhpValues();
        $rider->request('POST', $form->getUri(), $values, ['maintenance' => ['receipts' => [$this->photo('front.png'), $this->file('../../bill.pdf', self::PDF)]]]);

        self::assertContains('Service saved.', $this->flashes($rider));
        $service = $this->entityManager()->getRepository(Maintenance::class)->findOneBy(['odometer' => 11500]);
        self::assertSame('Ordered the part myself', $service->getComment());
        self::assertEqualsCanonicalizing(['front.png', 'bill.pdf'], $service->getReceipts()->map(static fn (Receipt $receipt): string => $receipt->getName())->toArray());
        self::assertEqualsCanonicalizing($service->getReceipts()->map(static fn (Receipt $receipt): string => $receipt->getFilename())->toArray(), $this->files());
        foreach ($this->files() as $file) {
            self::assertSame('0600', substr(sprintf('%o', fileperms($this->folder().'/'.$file)), -4));
        }
    }

    public function testReceiptsAreAddedShownAndDeletedOnThePageOfTheService(): void
    {
        $service = $this->service($this->bikeWithService());
        $rider = $this->browserInEnglish('rider');
        $url = '/dashboard/maintenance/'.$service->getId();

        self::assertSame(['Receipts saved.'], $this->add($rider, $url, [$this->photo('brakes.png')]));
        $receipt = $this->entityManager()->getRepository(Receipt::class)->findOneBy([]);
        $page = $rider->request('GET', $url);
        self::assertSame('brakes.png', $page->filter('.receipts__name')->text());

        $rider->request('GET', $page->filter('.receipts img')->attr('src'));
        self::assertResponseIsSuccessful();
        $headers = $rider->getResponse()->headers;
        self::assertSame(['image/png', 'nosniff'], [$headers->get('Content-Type'), $headers->get('X-Content-Type-Options')]);
        self::assertStringContainsString('private', $headers->get('Cache-Control'));
        self::assertStringNotContainsString('public', $headers->get('Cache-Control'));

        $rider->submit($page->filter('.receipts form')->form());
        self::assertSame(['Receipt deleted.'], $this->flashes($rider));
        self::assertNull($this->reload(Receipt::class, $receipt));
        self::assertSame([], $this->files());
        self::assertNotNull($this->reload(Maintenance::class, $service));
    }

    public function testOnlyPhotosAndPdfsAreTaken(): void
    {
        $url = '/dashboard/maintenance/'.$this->service($this->bikeWithService())->getId();
        $rider = $this->browserInEnglish('rider');

        self::assertSame(['Choose a photo (JPEG, PNG, WebP) or a PDF file.'], $this->add($rider, $url, [$this->file('page.jpg', '<html><script>alert(1)</script></html>')]), 'What a file is called does not count.');
        self::assertSame(['Choose a photo (JPEG, PNG, WebP) or a PDF file.'], $this->add($rider, $url, [$this->file('drawing.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script/></svg>')]));
        self::assertSame(['Choose at least one file.'], $this->add($rider, $url, []));
        self::assertSame(['You can add at most 10 files at once.'], $this->add($rider, $url, array_map(fn (int $n): UploadedFile => $this->photo($n.'.png'), range(1, 11))));
        self::assertSame([], $this->files());
        self::assertSame(0, $this->entityManager()->getRepository(Receipt::class)->count([]));
    }

    public function testOnlyTheOwnerGetsToThem(): void
    {
        $service = $this->service($this->bikeWithService());
        $this->add($this->browserInEnglish('rider'), '/dashboard/maintenance/'.$service->getId(), [$this->photo('a.png')]);
        $receipt = $this->entityManager()->getRepository(Receipt::class)->findOneBy([]);

        foreach (['other-rider', 'admin'] as $username) {
            $someone = $this->browser($username);
            $someone->request('GET', '/dashboard/receipt/'.$receipt->getId());
            self::assertResponseStatusCodeSame(404);
            $someone->request('POST', '/dashboard/receipt/'.$receipt->getId().'/delete');
            self::assertResponseStatusCodeSame(404);
            $someone->request('POST', '/dashboard/maintenance/'.$service->getId().'/receipts');
            self::assertResponseStatusCodeSame(404);
        }
        $this->browser(null)->request('GET', '/dashboard/receipt/'.$receipt->getId());
        self::assertResponseRedirects();
        self::assertCount(1, $this->files());
    }

    public function testDeletingNeedsTheTokenOfTheForm(): void
    {
        $service = $this->service($this->bikeWithService());
        $rider = $this->browserInEnglish('rider');
        $this->add($rider, '/dashboard/maintenance/'.$service->getId(), [$this->photo('a.png')]);
        $receipt = $this->entityManager()->getRepository(Receipt::class)->findOneBy([]);

        $rider->request('POST', '/dashboard/receipt/'.$receipt->getId().'/delete', ['_token' => 'made-up']);
        self::assertResponseStatusCodeSame(403);
        self::assertCount(1, $this->files());
    }

    public function testTheyGoWithTheServiceAndWithTheVehicle(): void
    {
        $bike = $this->bikeWithService();
        $other = $this->bikeWithService('other-rider', 'Other');
        $this->add($this->browserInEnglish('other-rider'), '/dashboard/maintenance/'.$this->service($other)->getId(), [$this->photo('other.png')]);
        $rider = $this->browserInEnglish('rider');
        $url = '/dashboard/maintenance/'.$this->service($bike)->getId();

        $this->add($rider, $url, [$this->photo('a.png')]);
        $rider->submit($rider->request('GET', $url)->filter('form[action$="'.substr($url, 10).'/delete"]')->form());
        self::assertResponseRedirects();
        self::assertCount(1, $this->files(), 'Only the receipt of the other vehicle is left.');

        $this->addService($this->entityManager()->find(Bike::class, $bike->getId()), 'today -5 days', 12000, []);
        $this->add($rider, '/dashboard/maintenance/'.$this->service($bike)->getId(), [$this->photo('b.png'), $this->photo('c.png')]);
        self::assertCount(3, $this->files());
        $rider->submit($rider->request('GET', '/dashboard/bike/'.$bike->getId().'/delete')->filter('form[action$="/delete"]')->form());
        self::assertResponseRedirects();
        self::assertNull($this->reload(Bike::class, $bike));
        self::assertCount(1, $this->files());
        self::assertSame(1, $this->entityManager()->getRepository(Receipt::class)->count([]));
    }

    public function testAMissingFileIsNotAnErrorPage(): void
    {
        $service = $this->service($this->bikeWithService());
        $rider = $this->browserInEnglish('rider');
        $url = '/dashboard/maintenance/'.$service->getId();
        $this->add($rider, $url, [$this->photo('a.png')]);
        $receipt = $this->entityManager()->getRepository(Receipt::class)->findOneBy([]);
        $this->emptyFolder();

        $rider->request('GET', '/dashboard/receipt/'.$receipt->getId());
        self::assertResponseStatusCodeSame(404);
        $rider->submit($rider->request('GET', $url)->filter('.receipts form')->form());
        self::assertSame(['Receipt deleted.'], $this->flashes($rider));
    }

    private function bikeWithService(string $owner = 'rider', string $name = 'Tracer'): Bike
    {
        $bike = $this->addBike($owner, null, $name);
        $this->addService($bike, 'today -20 days', 11000, []);

        return $bike;
    }

    private function service(Bike $bike): Maintenance
    {
        return $this->entityManager()->getRepository(Maintenance::class)->findOneBy(['bike' => $bike->getId()]);
    }

    /**
     * @param UploadedFile[] $files
     *
     * @return list<string>
     */
    private function add(KernelBrowser $client, string $url, array $files): array
    {
        $form = $client->request('GET', $url)->filter('#receipts form[name="add_receipts"]')->form();
        $client->request('POST', $form->getUri(), $form->getPhpValues(), ['add_receipts' => ['files' => $files]]);

        return $this->flashes($client);
    }

    private function photo(string $name): UploadedFile
    {
        return $this->file($name, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    }

    private function file(string $name, string $content): UploadedFile
    {
        $this->sent[] = $path = tempnam(sys_get_temp_dir(), 'bikelog-receipt');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function folder(): string
    {
        return static::getContainer()->getParameter('receipts_directory');
    }

    /**
     * @return list<string>
     */
    private function files(): array
    {
        return array_map('basename', glob($this->folder().'/*') ?: []);
    }

    private function emptyFolder(): void
    {
        array_map('unlink', glob($this->folder().'/*') ?: []);
    }
}
