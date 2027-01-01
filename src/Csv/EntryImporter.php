<?php

namespace App\Csv;

use App\Entity\Bike\Bike;
use App\Entity\Maintenance\CreateMaintenanceCommand;
use App\Entity\MaintenanceTask\CreateMaintenanceTaskCommand;
use App\Entity\MaintenanceTask\MaintenanceTask;
use App\Entity\Refueling\CreateRefuelingCommand;
use App\Entity\Task\Task;
use App\Entity\User\User;
use App\Entity\Workshop\Workshop;
use App\Refueling\Currencies;
use App\Refueling\RefuelingChain;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Takes refuellings or services over from a CSV file.
 *
 * read() says what would become of each of them and changes nothing; save()
 * adds the new ones, all or none. What is recorded already, on the same day
 * with the same odometer reading, is left as it is, so a file can be sent
 * again after it was corrected or added to.
 */
final class EntryImporter
{
    private const MAX_ODOMETER = 9999999;
    private const MAX_LITRES = 999.99;
    private const MAX_HOURS = 999.99;
    private const MAX_AMOUNT = 99999999.99;
    private const MAX_FOREIGN_AMOUNT = 9999999999.99;
    private const MAX_COMMENT = 2048;

    private const DECIMALS = ['fuel', 'price', 'foreignAmount', 'cost', 'otherCosts', 'time', 'latitude', 'longitude'];

    public function __construct(
        private readonly EntryColumns $columns,
        private readonly TaskNames $taskNames,
        private readonly RefuelingChain $chain,
        private readonly EntityManagerInterface $entityManager,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @param array<string, string> $tasks     a name from Import::$unknownTasks => the id of the task it stands for
     * @param array<string, string> $workshops a name from Import::$unknownWorkshops => the id of one of workshopsFor()
     *
     * @throws CsvProblem when the file cannot be read at all
     */
    public function read(Bike $bike, string $bytes, array $tasks = [], array $workshops = []): Import
    {
        $table = CsvTable::read($bytes);
        ['kind' => $kind, 'places' => $places, 'ignored' => $ignored] = $this->columns->recognise($table->header);

        $rows = [];
        foreach ($table->rows as $number => $cells) {
            foreach (EntryColumns::OF[$kind] as $column) {
                $rows[$number][$column] = isset($places[$column]) ? ($cells[$places[$column]] ?? '') : '';
            }
        }
        if ($rows === []) {
            throw new CsvProblem('csv.file.onlyHeadings');
        }

        $numbers = [];
        foreach ($rows as $cells) {
            array_push($numbers, ...array_values(array_intersect_key($cells, array_flip(self::DECIMALS))));
        }
        $mark = Cell::decimalMark($numbers);

        return $kind === EntryColumns::REFUELINGS
            ? new Import($kind, $this->refuelings($bike, $rows, $mark), $ignored)
            : $this->services($bike, $rows, $mark, $ignored, $tasks, $workshops);
    }

    /**
     * Adds the new entries of the file to the vehicle.
     *
     * @return int how many
     */
    public function save(Bike $bike, Import $import, User $user): int
    {
        $commands = array_map(static fn (ImportedEntry $entry): object => $entry->command, $import->fresh());
        if ($commands === []) {
            return 0;
        }

        if ($import->kind === EntryColumns::REFUELINGS) {
            $this->chain->addAll($bike, $commands, $user);

            return count($commands);
        }

        $this->entityManager->wrapInTransaction(function () use ($bike, $commands, $user): void {
            foreach ($commands as $command) {
                $service = $bike->importMaintenance($command, $user);
                foreach ($command->maintenanceTaskCommands as $done) {
                    $service->createMaintenanceTask($done, $user);
                }
                $this->entityManager->persist($service);
            }
            $bike->maintenancesChanged();
        });

        return count($commands);
    }

    /**
     * Where a service of the vehicle can have been done: at the workshops of its owner, and at those already on record.
     *
     * @return list<Workshop>
     */
    public function workshopsFor(Bike $bike): array
    {
        $workshops = $bike->getOwner()->getWorkshops()->toArray();
        foreach ($bike->getMaintenances() as $service) {
            if ($service->getWorkshop() !== null && ! in_array($service->getWorkshop(), $workshops, true)) {
                $workshops[] = $service->getWorkshop();
            }
        }

        return array_values($workshops);
    }

    /**
     * @param array<int, array<string, string>> $rows
     *
     * @return list<ImportedEntry>
     */
    private function refuelings(Bike $bike, array $rows, ?string $mark): array
    {
        $recorded = [];
        foreach ($bike->getRefuelings() as $refueling) {
            $recorded[self::key($refueling->getDate(), $refueling->getOdometer())] = true;
        }

        $entries = [];
        $seen = [];
        foreach ($rows as $number => $cells) {
            $command = new CreateRefuelingCommand();
            $entry = $entries[] = new ImportedEntry($number, $command);
            $command->bike = $bike;
            $command->datetime = $this->day($entry, $cells['date']);
            $command->odometer = $this->odometer($entry, $cells['odometer']);
            $command->fuelQuantity = $this->decimal($entry, 'fuel', $cells['fuel'], $mark, 0.01, self::MAX_LITRES, true);
            $this->payment($entry, $command, $cells, $mark);
            $command->isTankFull = $this->yesOrNo($entry, 'full', $cells['full']);
            $command->isNotBreakingContinuum = $this->yesOrNo($entry, 'follows', $cells['follows']);
            $command->comment = $this->comment($entry, [CsvTable::typed($cells['comment'])]);
            $command->latitude = $this->decimal($entry, 'latitude', $cells['latitude'], $mark, -90, 90, false, 6);
            $command->longitude = $this->decimal($entry, 'longitude', $cells['longitude'], $mark, -180, 180, false, 6);
            if ($entry->state === ImportedEntry::WRONG) {
                continue;
            }

            $key = self::key($command->datetime, $command->odometer);
            $all = $key.' '.$command->fuelQuantity.' '.$command->price;
            if (isset($recorded[$key])) {
                $entry->state = ImportedEntry::RECORDED;
            } elseif (isset($seen[$all])) {
                $entry->isWrong($this->say('twice', ['%row%' => $seen[$all]]));
            } else {
                $seen[$all] = $number;
            }
        }
        $this->checkOrder($bike, $entries);

        return $entries;
    }

    /**
     * What was paid: euros, or an amount in another currency with or without
     * what it came to in euros. A file that has one amount and a currency
     * next to it means the amount in that currency.
     *
     * @param array<string, string> $cells
     */
    private function payment(ImportedEntry $entry, CreateRefuelingCommand $command, array $cells, ?string $mark): void
    {
        $currency = mb_strtoupper(trim($cells['currency']));
        $hasAmount = trim($cells['foreignAmount']) !== '';
        if ($currency === '' && $hasAmount) {
            $entry->isWrong($this->missing('currency'));
        } elseif ($currency !== '' && ! in_array($currency, Currencies::OFFERED, true)) {
            $entry->isWrong($this->unreadable('currency', $cells['currency']));
        }

        if ($currency === '' || $currency === Currencies::EURO) {
            $command->price = $this->decimal($entry, 'price', $cells['price'], $mark, 0, self::MAX_AMOUNT, true);

            return;
        }

        $command->currency = $currency;
        if ($hasAmount) {
            $command->price = $this->decimal($entry, 'foreignAmount', $cells['foreignAmount'], $mark, 0, self::MAX_FOREIGN_AMOUNT, true);
            $command->euros = $this->decimal($entry, 'price', $cells['price'], $mark, 0, self::MAX_AMOUNT, false);
        } else {
            $command->price = $this->decimal($entry, 'price', $cells['price'], $mark, 0, self::MAX_FOREIGN_AMOUNT, true);
        }
    }

    /**
     * @param array<int, array<string, string>> $rows
     * @param list<string>                      $ignored
     * @param array<string, string>             $taskChoices
     * @param array<string, string>             $workshopChoices
     */
    private function services(Bike $bike, array $rows, ?string $mark, array $ignored, array $taskChoices, array $workshopChoices): Import
    {
        $workshops = $this->workshopsFor($bike);

        $recorded = [];
        foreach ($bike->getMaintenances() as $service) {
            $key = self::key($service->getDate(), $service->getOdometer());
            $recorded[$key] ??= [];
            foreach ($service->getMaintenanceTasks() as $done) {
                $recorded[$key][] = self::what($done->getTask(), $done->getComment());
            }
        }

        $entries = [];
        $unknownTasks = [];
        $unknownWorkshops = [];
        foreach ($this->groups($rows) as $group) {
            $number = array_key_first($group);
            $command = new CreateMaintenanceCommand();
            $entry = $entries[] = new ImportedEntry($number, $command);
            $command->bike = $bike;
            $whole = $this->ofTheWhole($entry, $group);
            $command->date = $this->day($entry, $whole['date']);
            $command->odometer = $this->odometer($entry, $whole['odometer']);
            $command->spentTime = $this->decimal($entry, 'time', $whole['time'], $mark, 0, self::MAX_HOURS, false) ?? 0.0;
            $command->unspecifiedCosts = $this->decimal($entry, 'otherCosts', $whole['otherCosts'], $mark, 0, self::MAX_AMOUNT, false) ?? 0.0;
            $command->maintenanceTaskCommands = [];
            $newTasks = [];

            foreach ($group as $cells) {
                $name = CsvTable::typed($cells['task']);
                $note = CsvTable::typed($cells['taskNote']);
                $cost = $this->decimal($entry, 'cost', $cells['cost'], $mark, 0, self::MAX_AMOUNT, false) ?? 0.0;
                $task = $name === '' ? null : ($this->taskNames->find($name) ?? $this->chosen(Task::class, $taskChoices[$name] ?? ''));
                if ($name !== '' && $this->taskNames->find($name) === null) {
                    $newTasks[] = $name;
                }
                if ($task === null && $name === '' && $note === '') {
                    // It was paid for, and the file does not say what it was.
                    $command->unspecifiedCosts = round($command->unspecifiedCosts + $cost, 2);
                    continue;
                }
                // What is not among the tasks stays a job in the words of the file.
                $done = new CreateMaintenanceTaskCommand();
                $done->task = $task;
                $done->cost = $cost;
                $done->comment = $this->comment($entry, $task === null ? [$name, $note] : [$note]);
                $command->maintenanceTaskCommands[] = $done;
            }

            $place = CsvTable::typed($whole['workshop']);
            $workshop = self::named($workshops, $place);
            // None of them means at home.
            $command->workshop = $workshop ?? self::withId($workshops, $workshopChoices[$place] ?? '');
            $comments = array_map(static fn (array $cells): string => CsvTable::typed($cells['comment']), $group);
            if ($workshop === null && $place !== '') {
                $comments[] = $this->say('atWorkshop', ['%name%' => $place]);
            }
            $command->comment = $this->comment($entry, $comments);

            if ($entry->state === ImportedEntry::WRONG) {
                continue;
            }
            if ($command->maintenanceTaskCommands === [] && $command->unspecifiedCosts <= 0 && $command->comment === '') {
                $entry->isWrong($this->say('nothingDone'));
                continue;
            }

            $there = $recorded[self::key($command->date, $command->odometer)] ?? null;
            if ($there !== null) {
                $entry->state = ImportedEntry::RECORDED;
                $without = [];
                foreach ($command->maintenanceTaskCommands as $done) {
                    if (! in_array(self::what($done->task, $done->comment), $there, true)) {
                        $without[] = $done->task?->getLocalizedName($this->translator->getLocale()) ?? $done->comment;
                    }
                }
                if ($without !== []) {
                    $entry->remarks[] = $this->say('recordedWithout', ['%tasks%' => implode(', ', array_unique($without))]);
                }
                continue;
            }

            array_push($unknownTasks, ...$newTasks);
            if ($workshop === null) {
                $unknownWorkshops[] = $place;
            }
        }
        $this->checkOrder($bike, $entries);

        return new Import(EntryColumns::SERVICES, $entries, $ignored, self::mostUsed($unknownTasks), self::mostUsed($unknownWorkshops));
    }

    /**
     * What was done, to compare: the task, or the words when there is none.
     */
    private static function what(?Task $task, string $words): string
    {
        return $task === null ? 'in words: '.mb_strtolower(MaintenanceTask::plain($words)) : $task->getId()->toString();
    }

    /**
     * @param list<string> $names
     *
     * @return list<string> each once, the one that is used most first
     */
    private static function mostUsed(array $names): array
    {
        $uses = array_count_values($names);
        arsort($uses);

        return array_map('strval', array_keys($uses));
    }

    /**
     * Which rows are one service: those with the same number, or else those of one day, reading and workshop.
     *
     * @param array<int, array<string, string>> $rows
     *
     * @return list<non-empty-array<int, array<string, string>>>
     */
    private function groups(array $rows): array
    {
        $groups = [];
        foreach ($rows as $number => $cells) {
            $key = match (true) {
                $cells['service'] !== '' => 'number '.$cells['service'],
                $cells['date'] === '' || $cells['odometer'] === '' => 'row '.$number,
                default => implode("\n", [Cell::day($cells['date'])?->format('Y-m-d') ?? $cells['date'], Cell::whole($cells['odometer']) ?? $cells['odometer'], mb_strtolower($cells['workshop'])]),
            };
            $groups[$key][$number] = $cells;
        }

        return array_values($groups);
    }

    /**
     * What is said of a service as a whole: in one of its rows, or the same in each.
     *
     * @param non-empty-array<int, array<string, string>> $group
     *
     * @return array<string, string>
     */
    private function ofTheWhole(ImportedEntry $entry, array $group): array
    {
        $whole = [];
        foreach (['date', 'odometer', 'workshop', 'time', 'otherCosts'] as $column) {
            $said = array_unique(array_filter(array_column($group, $column), static fn (string $cell): bool => $cell !== ''));
            if (count($said) > 1) {
                $entry->isWrong($this->say('differs', ['%column%' => $this->heading($column), '%values%' => implode(', ', $said)]));
            }
            $whole[$column] = (string) reset($said);
        }

        return $whole;
    }

    /**
     * An odometer only goes up. Each new entry has to fit between what is
     * recorded on the days around it, and between the other entries of the
     * file. Where those do not fit together, the fewest that are in the way
     * of the others are the ones that are wrong.
     *
     * @param list<ImportedEntry> $entries
     */
    private function checkOrder(Bike $bike, array $entries): void
    {
        foreach ($entries as $entry) {
            if ($entry->state !== ImportedEntry::NEW) {
                continue;
            }
            $bounds = $bike->getOdometerBoundsOn($entry->day());
            if ($entry->odometer() < $bounds['min']) {
                $entry->isWrong($this->translator->trans($bounds['minDate'] === null ? 'entry.odometer_below_purchase' : 'entry.odometer_below', [
                    '%minimum%' => number_format($bounds['min']),
                    '%date%' => $bounds['minDate']?->format('j. n. Y') ?? '',
                ], 'validators'));
            } elseif ($bounds['max'] !== null && $entry->odometer() > $bounds['max']) {
                $entry->isWrong($this->translator->trans('entry.odometer_above', [
                    '%maximum%' => number_format($bounds['max']),
                    '%date%' => $bounds['maxDate']->format('j. n. Y'),
                ], 'validators'));
            }
        }

        $ordered = array_values(array_filter($entries, static fn (ImportedEntry $entry): bool => $entry->state === ImportedEntry::NEW));
        usort($ordered, static fn (ImportedEntry $a, ImportedEntry $b): int => [$a->day()->format('Y-m-d'), $a->odometer()] <=> [$b->day()->format('Y-m-d'), $b->odometer()]);
        $fits = self::longestRise(array_map(static fn (ImportedEntry $entry): int => $entry->odometer(), $ordered));
        foreach ($ordered as $place => $entry) {
            if (isset($fits[$place])) {
                continue;
            }
            // The nearest one it does not fit with says most about what is wrong.
            $nearest = null;
            foreach (array_keys($fits) as $other) {
                $inTheWay = $other < $place ? $ordered[$other]->odometer() > $entry->odometer() : $ordered[$other]->odometer() < $entry->odometer();
                if ($inTheWay && ($nearest === null || abs($other - $place) < abs($nearest - $place))) {
                    $nearest = $other;
                }
            }
            $entry->isWrong($this->say('order', [
                '%row%' => $ordered[$nearest]->row,
                '%odometer%' => number_format($ordered[$nearest]->odometer()),
                '%date%' => $ordered[$nearest]->day()->format('j. n. Y'),
            ]));
        }
    }

    /**
     * The places of as many numbers as possible that never go down.
     *
     * @param list<int> $numbers
     *
     * @return array<int, true>
     */
    private static function longestRise(array $numbers): array
    {
        $ends = [];
        $before = [];
        foreach ($numbers as $place => $number) {
            $low = 0;
            $high = count($ends);
            while ($low < $high) {
                $middle = intdiv($low + $high, 2);
                if ($numbers[$ends[$middle]] <= $number) {
                    $low = $middle + 1;
                } else {
                    $high = $middle;
                }
            }
            $before[$place] = $low > 0 ? $ends[$low - 1] : null;
            $ends[$low] = $place;
        }

        $places = [];
        for ($place = $ends === [] ? null : $ends[count($ends) - 1]; $place !== null; $place = $before[$place]) {
            $places[$place] = true;
        }

        return $places;
    }

    private function day(ImportedEntry $entry, string $cell): ?\DateTime
    {
        $day = Cell::day($cell);
        if ($day === null) {
            $entry->isWrong($cell === '' ? $this->missing('date') : $this->say('date', ['%value%' => $cell]));

            return null;
        }
        if ($day > new \DateTimeImmutable('today')) {
            $entry->isWrong($this->say('future', ['%value%' => $cell]));
        }

        return \DateTime::createFromImmutable($day);
    }

    private function odometer(ImportedEntry $entry, string $cell): ?int
    {
        $odometer = Cell::whole($cell);
        if ($cell === '') {
            $entry->isWrong($this->missing('odometer'));
        } elseif ($odometer === null || $odometer > self::MAX_ODOMETER) {
            $entry->isWrong($this->unreadable('odometer', $cell));
        }

        return $odometer;
    }

    private function decimal(ImportedEntry $entry, string $column, string $cell, ?string $mark, float $least, float $most, bool $needed, int $decimals = 2): ?float
    {
        if ($cell === '') {
            if ($needed) {
                $entry->isWrong($this->missing($column));
            }

            return null;
        }

        $number = Cell::decimal($cell, $mark);
        if ($number === null) {
            $entry->isWrong(Cell::decimal($cell, '.') === null ? $this->unreadable($column, $cell) : $this->say('ambiguous', ['%column%' => $this->heading($column), '%value%' => $cell]));

            return null;
        }
        $number = round($number, $decimals);
        if ($number < $least || $number > $most) {
            $entry->isWrong($this->unreadable($column, $cell));
        }

        return $number;
    }

    private function yesOrNo(ImportedEntry $entry, string $column, string $cell): bool
    {
        $answer = Cell::yesOrNo($cell, true);
        if ($answer === null) {
            $entry->isWrong($this->unreadable($column, $cell));
        }

        return $answer ?? true;
    }

    /**
     * @param array<string> $parts
     */
    private function comment(ImportedEntry $entry, array $parts): string
    {
        $comment = implode('; ', array_unique(array_filter($parts, static fn (string $part): bool => $part !== '')));
        if (mb_strlen($comment) > self::MAX_COMMENT) {
            $entry->isWrong($this->say('commentTooLong', ['%most%' => self::MAX_COMMENT]));
        }

        return $comment;
    }

    private static function key(\DateTimeInterface $day, int $odometer): string
    {
        return $day->format('Y-m-d').' '.$odometer;
    }

    /**
     * @param list<Workshop> $workshops
     */
    private static function named(array $workshops, string $name): ?Workshop
    {
        foreach ($workshops as $workshop) {
            if (mb_strtolower(trim($workshop->getName())) === mb_strtolower($name)) {
                return $workshop;
            }
        }

        return null;
    }

    /**
     * @param list<Workshop> $workshops
     */
    private static function withId(array $workshops, string $id): ?Workshop
    {
        foreach ($workshops as $workshop) {
            if ($workshop->getId()->toString() === $id) {
                return $workshop;
            }
        }

        return null;
    }

    private function chosen(string $class, string $id): ?object
    {
        return \Ramsey\Uuid\Uuid::isValid($id) ? $this->entityManager->find($class, $id) : null;
    }

    private function heading(string $column): string
    {
        return $this->translator->trans('csv.column.'.$column);
    }

    private function missing(string $column): string
    {
        return $this->say('missing', ['%column%' => $this->heading($column)]);
    }

    private function unreadable(string $column, string $cell): string
    {
        return $this->say('unreadable', ['%column%' => $this->heading($column), '%value%' => $cell]);
    }

    /**
     * @param array<string, string|int> $parameters
     */
    private function say(string $what, array $parameters = []): string
    {
        return $this->translator->trans('csv.entry.'.$what, $parameters);
    }
}
