<?php

namespace App\Tests\Entity;

use App\Entity\Base\Base;
use App\Entity\User\User;
use PHPUnit\Framework\TestCase;

/**
 * When something was created and when it was last changed are two dates.
 */
final class BaseDatesTest extends TestCase
{
    public function testTheLastUpdateIsUnknownUntilThereIsOne(): void
    {
        $entry = $this->entryFrom('2020-03-01');

        self::assertSame('1. 3. 2020', $entry->getCreatedOnString());
        self::assertNull($entry->getUpdatedOn());
        self::assertNull($entry->getUpdatedOnString());
        self::assertNull($entry->getUpdatedBy());
    }

    public function testTheLastUpdateIsNotTheDayOfCreation(): void
    {
        $entry = $this->entryFrom('2020-03-01');
        $editor = $this->createStub(User::class);
        $before = new \DateTimeImmutable();
        $entry->change($editor);

        self::assertEqualsWithDelta($before->getTimestamp(), $entry->getUpdatedOn()->getTimestamp(), 5);
        self::assertSame($entry->getUpdatedOn()->format('j. n. Y'), $entry->getUpdatedOnString());
        self::assertSame($editor, $entry->getUpdatedBy());
        self::assertSame('1. 3. 2020', $entry->getCreatedOnString());
    }

    private function entryFrom(string $day): Base
    {
        return new class($this->createStub(User::class), $day) extends Base {
            public function __construct(User $user, string $day)
            {
                parent::__construct($user);
                $this->createdOn = new \DateTime($day);
            }

            public function change(User $user): void
            {
                $this->updateBase($user);
            }
        };
    }
}
