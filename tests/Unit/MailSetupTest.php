<?php

namespace App\Tests\Unit;

use App\Notification\MailSetup;
use PHPUnit\Framework\TestCase;

class MailSetupTest extends TestCase
{
    /**
     * @dataProvider transports
     */
    public function testOnlyATransportThatDeliversCountsAsSetUp(string $dsn, bool $configured): void
    {
        self::assertSame($configured, (new MailSetup($dsn, 'bikelog@example.test'))->isConfigured());
    }

    public static function transports(): iterable
    {
        yield 'what the application ships with' => ['null://null', false];
        yield 'the same, written differently' => [' NULL://default ', false];
        yield 'nothing at all' => ['', false];
        yield 'a mail server' => ['smtp://user:secret@mail.example.com:587', true];
        yield 'the local sendmail' => ['sendmail://default', true];
    }

    public function testTheSenderMayCarryAName(): void
    {
        $from = (new MailSetup('smtp://x', 'BikeLog <bikelog@example.com>'))->from();

        self::assertSame('bikelog@example.com', $from->getAddress());
        self::assertSame('BikeLog', $from->getName());
        self::assertSame('plain@example.com', (new MailSetup('smtp://x', 'plain@example.com'))->from()->getAddress());
    }
}
