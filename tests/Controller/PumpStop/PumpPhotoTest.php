<?php

namespace App\Tests\Controller\PumpStop;

use App\Bike\VehicleRemover;
use App\Entity\Bike\Bike;
use App\Entity\PumpStop\PumpPhoto;
use App\Entity\PumpStop\PumpStop;
use App\Entity\Refueling\Refueling;
use App\Tests\Support\CatalogueWebTestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Photos now, figures later: a refuelling starts with photos only, waits for
 * its figures, and lets go of the photos once they are there.
 */
final class PumpPhotoTest extends CatalogueWebTestCase
{
    private Bike $bike;
    private KernelBrowser $rider;
    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enforceForeignKeys();
        $this->bike = $this->addBike('rider', null, 'Tracer');
        $this->addRefueling($this->bike, 'today -9 days', 20000);
        $this->rider = $this->browserInEnglish('rider');
        $this->folder = (string) static::getContainer()->getParameter('pump_photos_directory');
        array_map('unlink', $this->files());
    }

    public function testItWaitsForItsFiguresWithThePhotosBesideThem(): void
    {
        $stop = $this->withoutFigures();
        self::assertSame('waiting', $this->send($stop)['state']);
        $photo = $this->newId();
        self::assertSame('kept', $this->sendPhoto($stop['id'], $photo));
        self::assertSame('kept', $this->sendPhoto($stop['id'], $photo), 'The answer got lost, and it is sent again.');
        self::assertSame('kept', $this->sendPhoto($stop['id'], $this->newId()));
        self::assertCount(2, $this->files());

        self::assertStringContainsString('1 refuelling waiting for its figures', $this->rider->request('GET', '/dashboard')->filter('.leads--waiting')->text());
        $page = $this->rider->request('GET', '/dashboard/waiting');
        self::assertSame(['Refuellings waiting for their figures'], $page->filter('h2')->each(static fn ($title): string => $title->text()));
        self::assertCount(0, $page->filter('.waiting__why'), 'That the figures are missing is no fault.');

        $page = $this->rider->click($page->selectLink('Enter the figures')->link());
        $sent = json_decode($page->filter('.pump')->attr('data-waiting'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([], $sent['problems']);
        self::assertSame($photo, $sent['photos'][0]['id']);
        self::assertCount(2, $sent['photos']);

        ob_start();
        $this->rider->request('GET', $sent['photos'][0]['url']);
        ob_end_clean();
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/png');
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
    }

    public function testThePhotosGoOnceTheFiguresAreThere(): void
    {
        $stop = $this->withoutFigures();
        $this->send($stop);
        $this->sendPhoto($stop['id'], $this->newId());

        self::assertSame('rejected', $this->send($this->withFigures($stop, 19000), keep: false)['state']);
        self::assertCount(1, $this->files(), 'Until the figures fit they are needed.');
        self::assertSame('recorded', $this->send($this->withFigures($stop, 20200), keep: false)['state']);
        self::assertSame([], $this->files());
        self::assertSame(0, $this->howMany(PumpPhoto::class));
        self::assertSame('notWanted', $this->sendPhoto($stop['id'], $this->newId()), 'One that comes late is of no use any more.');
    }

    public function testThePhotosStayWhenTheRiderWantsThem(): void
    {
        $stop = $this->withoutFigures();
        $this->send($stop);
        $this->sendPhoto($stop['id'], $this->newId());
        $this->send(['keepsPhotos' => true] + $this->withFigures($stop, 20200), keep: false);
        self::assertSame('kept', $this->sendPhoto($stop['id'], $this->newId()), 'The others can still be on the phone.');
        self::assertCount(2, $this->files());

        $url = '/dashboard/refueling/'.$this->saved(20200)->getId().'/edit';
        $page = $this->rider->request('GET', $url);
        self::assertCount(2, $page->filter('.kept-photos img'));
        $this->rider->submit($page->filter('.kept-photos form')->form());
        self::assertResponseRedirects($url);
        self::assertSame([], $this->files());
        self::assertCount(0, $this->rider->request('GET', $url)->filter('.kept-photos'));
    }

    public function testThePhotosGoWithWhatTheyBelongTo(): void
    {
        // Discarded before the figures were entered.
        $stop = $this->withoutFigures();
        $this->send($stop);
        $this->sendPhoto($stop['id'], $this->newId());
        $this->rider->submit($this->rider->request('GET', '/dashboard/waiting')->filter('form[action$="/discard"]')->form());
        self::assertSame([], $this->files());
        self::assertSame(0, $this->howMany(PumpStop::class));

        // The refuelling is deleted.
        $stop = $this->withoutFigures();
        $this->send($stop);
        $this->sendPhoto($stop['id'], $this->newId());
        $this->send(['keepsPhotos' => true] + $this->withFigures($stop, 20200), keep: false);
        $page = $this->rider->request('GET', '/dashboard/refueling/'.$this->saved(20200)->getId().'/edit');
        $this->rider->submit($page->filter('form[action^="/dashboard/refueling"][action$="/delete"]')->form());
        self::assertSame([], $this->files());

        // The vehicle is deleted.
        $stop = $this->withoutFigures();
        $this->send($stop);
        $this->sendPhoto($stop['id'], $this->newId());
        $this->entityManager()->clear();
        static::getContainer()->get(VehicleRemover::class)->remove($this->reload(Bike::class, $this->bike));
        self::assertSame([], $this->files());
        self::assertSame(0, $this->howMany(PumpPhoto::class));
    }

    public function testTheyAreNobodyElsesBusiness(): void
    {
        $stop = $this->withoutFigures();
        $this->send($stop);
        $photo = $this->newId();
        $this->sendPhoto($stop['id'], $photo);

        $other = $this->browserInEnglish('other-rider');
        $other->request('GET', '/dashboard/pump-photos/'.$photo);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('notWanted', $this->sendPhoto($stop['id'], $this->newId(), browser: $other));
        $other->request('POST', '/dashboard/pump-stops/'.$stop['id'].'/photos/delete');
        self::assertResponseStatusCodeSame(404);
        self::assertCount(1, $this->files());
    }

    public function testOnlyPicturesAreTaken(): void
    {
        $stop = $this->withoutFigures();
        $this->send($stop);

        self::assertSame('unreadable', $this->sendPhoto($stop['id'], $this->newId(), '<?php echo 1;'), 'Whatever it says it is.');
        self::assertSame('unreadable', $this->sendPhoto($stop['id'], $this->newId(), '<svg xmlns="http://www.w3.org/2000/svg"/>', 'image/svg+xml'));
        // The kinds of content that another site could make a browser send.
        foreach (['text/plain', 'multipart/form-data', 'application/x-www-form-urlencoded'] as $type) {
            self::assertSame('unreadable', $this->sendPhoto($stop['id'], $this->newId(), type: $type));
        }
        self::assertSame('notWanted', $this->sendPhoto($this->newId(), $this->newId()));
        self::assertSame([], $this->files());
    }

    /**
     * The one after it cannot be measured, those after that can, and all of
     * them are once the figures are entered.
     */
    public function testWhatIsEnteredMeanwhileIsMeasuredAsSoonAsItCanBe(): void
    {
        $stop = $this->withoutFigures(-5);
        $this->send($stop);
        $figures = fn (): array => json_decode($this->rider->request('GET', '/dashboard/refueling/new')->filter('#refueling_bike option')->attr('data-figures'), true);
        self::assertSame($this->day(-5), $figures()['waits']);

        $this->send($this->withFigures($this->withoutFigures(-3), 20400), keep: false);
        self::assertNull($this->saved(20400)->getConsumption());
        self::assertNull($figures()['waits'], 'The next one is measured from this one.');
        $this->send($this->withFigures($this->withoutFigures(-1), 20600), keep: false);
        self::assertEqualsWithDelta(5.0, $this->saved(20600)->getConsumption(), 0.001);

        $this->send($this->withFigures($stop, 20200), keep: false);
        foreach ([20200, 20400, 20600] as $odometer) {
            self::assertEqualsWithDelta(5.0, $this->saved($odometer)->getConsumption(), 0.001);
        }
    }

    public function testTwoOnOneDayAreToldApartByTheirTime(): void
    {
        $morning = ['time' => '08:00'] + $this->withoutFigures();
        $this->send($morning);
        $this->send(['time' => '12:00'] + $this->withFigures($this->withoutFigures(), 20400), keep: false);
        $this->send(['time' => '18:00'] + $this->withFigures($this->withoutFigures(), 20600), keep: false);

        self::assertNull($this->saved(20400)->getConsumption());
        self::assertEqualsWithDelta(5.0, $this->saved(20600)->getConsumption(), 0.001);
    }

    public function testInTheSameMinuteTheOneThatWaitsCountsAsTheFirst(): void
    {
        $this->send($this->withoutFigures());
        $this->send($this->withFigures($this->withoutFigures(), 20400), keep: false);

        self::assertNull($this->saved(20400)->getConsumption(), 'No figure is better than a wrong one.');
    }

    private function withoutFigures(int $day = 0): array
    {
        return [
            'id' => $this->newId(),
            'day' => $this->day($day),
            'time' => '09:30',
            'latitude' => 46.05,
            'longitude' => 14.5,
            'paid' => null,
            'currency' => 'EUR',
            'euros' => null,
            'comment' => '',
            'keepsPhotos' => false,
            'turns' => [['vehicle' => (string) $this->bike->getId(), 'name' => '', 'odometer' => null, 'reading' => null, 'full' => true, 'follows' => true]],
        ];
    }

    private function withFigures(array $stop, int $odometer): array
    {
        return ['paid' => 15.5, 'turns' => [['odometer' => $odometer, 'reading' => 10] + $stop['turns'][0]]] + $stop;
    }

    private function send(array $stop, bool $keep = true): array
    {
        $this->rider->request('POST', '/dashboard/pump-stops', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'user' => (string) $this->user('rider')->getId(),
            'keep' => $keep,
            'stop' => $stop,
        ], JSON_THROW_ON_ERROR));
        $this->entityManager()->clear();

        return json_decode((string) $this->rider->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function sendPhoto(string $stop, string $id, ?string $content = null, string $type = 'image/png', ?KernelBrowser $browser = null): string
    {
        $content ??= (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
        $browser ??= $this->rider;
        $browser->request('POST', '/dashboard/pump-stops/'.$stop.'/photos/'.$id, [], [], ['CONTENT_TYPE' => $type], $content);
        $this->entityManager()->clear();

        return json_decode((string) $browser->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['state'];
    }

    private function saved(int $odometer): Refueling
    {
        $this->entityManager()->clear();

        return $this->entityManager()->getRepository(Refueling::class)->findOneBy(['odometer' => $odometer]);
    }

    private function howMany(string $class): int
    {
        return $this->entityManager()->getRepository($class)->count([]);
    }

    /**
     * @return string[]
     */
    private function files(): array
    {
        return glob($this->folder.'/*') ?: [];
    }

    private function newId(): string
    {
        return (string) Uuid::uuid4();
    }

    private function day(int $offset): string
    {
        return (new \DateTime(sprintf('today %+d days', $offset)))->format('Y-m-d');
    }
}
