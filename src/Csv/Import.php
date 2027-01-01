<?php

namespace App\Csv;

/**
 * What a file would add to a vehicle, to look at before anything is saved.
 */
final class Import
{
    /**
     * @param string              $kind              EntryColumns::REFUELINGS or SERVICES
     * @param list<ImportedEntry> $entries           in the order of the file
     * @param list<string>        $ignoredColumns    headings that say nothing to the app
     * @param list<string>        $unknownTasks      what was done, in words that name no task here; the most used first
     * @param list<string>        $unknownWorkshops  where, in words that name no workshop of the rider; '' when it does not say
     */
    public function __construct(
        public readonly string $kind,
        public readonly array $entries,
        public readonly array $ignoredColumns,
        public readonly array $unknownTasks = [],
        public readonly array $unknownWorkshops = [],
    ) {
    }

    /**
     * @return list<ImportedEntry>
     */
    public function in(string $state): array
    {
        return array_values(array_filter($this->entries, static fn (ImportedEntry $entry): bool => $entry->state === $state));
    }

    /**
     * @return list<ImportedEntry> the oldest first
     */
    public function fresh(): array
    {
        $fresh = $this->in(ImportedEntry::NEW);
        usort($fresh, static fn (ImportedEntry $a, ImportedEntry $b): int => [$a->day(), $a->odometer(), $a->row] <=> [$b->day(), $b->odometer(), $b->row]);

        return $fresh;
    }

    /**
     * @return list<ImportedEntry>
     */
    public function recorded(): array
    {
        return $this->in(ImportedEntry::RECORDED);
    }

    /**
     * @return list<ImportedEntry>
     */
    public function wrong(): array
    {
        return $this->in(ImportedEntry::WRONG);
    }
}
