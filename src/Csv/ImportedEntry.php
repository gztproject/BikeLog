<?php

namespace App\Csv;

use App\Entity\Maintenance\CreateMaintenanceCommand;
use App\Entity\Refueling\CreateRefuelingCommand;

/**
 * A refuelling or a service as it stands in a file, and what becomes of it.
 */
final class ImportedEntry
{
    /** Will be added. */
    public const NEW = 'new';
    /** Is there already, and stays as it is. */
    public const RECORDED = 'recorded';
    /** Cannot be added as it stands. */
    public const WRONG = 'wrong';

    public string $state = self::NEW;

    /** @var list<string> what is wrong, or what differs from the one that is recorded; for the reader */
    public array $remarks = [];

    /**
     * @param int $row its row in a spreadsheet, the first one when it has several
     */
    public function __construct(
        public readonly int $row,
        public readonly CreateRefuelingCommand|CreateMaintenanceCommand $command,
    ) {
    }

    public function isWrong(string $remark): void
    {
        $this->state = self::WRONG;
        $this->remarks[] = $remark;
    }

    public function day(): ?\DateTimeInterface
    {
        return $this->command instanceof CreateRefuelingCommand ? $this->command->datetime : $this->command->date;
    }

    public function odometer(): ?int
    {
        return $this->command->odometer;
    }
}
