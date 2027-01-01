<?php

namespace App\Csv;

use App\Entity\Bike\Bike;
use App\Entity\Maintenance\Maintenance;
use App\Entity\Refueling\Refueling;
use App\Refueling\RefuelingChain;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Writes the refuellings or the services of a vehicle as a CSV file, the
 * oldest first. Days and numbers are written the Slovenian way in both
 * languages, 31. 12. 2026 and 12,45. EntryImporter reads it back.
 */
final class EntryExporter
{
    public function __construct(
        private readonly EntryColumns $columns,
        private readonly TaskNames $taskNames,
        private readonly RefuelingChain $chain,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function export(Bike $bike, string $kind): string
    {
        return CsvTable::write(
            $this->columns->headings($kind),
            $kind === EntryColumns::REFUELINGS ? $this->refuelings($bike) : $this->services($bike)
        );
    }

    /**
     * @return iterable<list<string>>
     */
    private function refuelings(Bike $bike): iterable
    {
        $startsNewChain = $this->chain->startsNewChain($bike);
        /** @var Refueling $refueling */
        foreach ($bike->getRefuelingsInOrder() as $refueling) {
            yield [
                $refueling->getDateString(),
                (string) $refueling->getOdometer(),
                self::number($refueling->getFuelQuantity()),
                $refueling->getPrice() === null ? '' : self::number($refueling->getPrice()),
                $refueling->isPaidInEuros() ? '' : self::number($refueling->getPaidAmount()),
                $refueling->isPaidInEuros() ? '' : $refueling->getPaidCurrency(),
                $this->yesOrNo($refueling->isTankFull()),
                $this->yesOrNo(! $startsNewChain->contains($refueling)),
                $refueling->getConsumption() === null ? '' : self::number($refueling->getConsumption()),
                CsvTable::text($refueling->getComment()),
                $refueling->getLatitude() === null ? '' : self::number($refueling->getLatitude(), 6),
                $refueling->getLongitude() === null ? '' : self::number($refueling->getLongitude(), 6),
            ];
        }
    }

    /**
     * A row for each task. What belongs to the service as a whole stands in
     * its first row only, so that a column can be added up.
     *
     * @return iterable<list<string>>
     */
    private function services(Bike $bike): iterable
    {
        $services = $bike->getMaintenances()->toArray();
        usort($services, static fn (Maintenance $a, Maintenance $b): int => [$a->getDate()->format('Y-m-d'), $a->getOdometer(), $a->getCreatedOn()] <=> [$b->getDate()->format('Y-m-d'), $b->getOdometer(), $b->getCreatedOn()]);

        foreach ($services as $place => $service) {
            $first = true;
            foreach ($service->getTasksInOrder() ?: [null] as $done) {
                yield [
                    (string) ($place + 1),
                    $service->getDateString(),
                    (string) $service->getOdometer(),
                    $done === null ? '' : CsvTable::text($done->getTask() === null ? $done->getDescription() : $this->taskNames->of($done->getTask(), $this->translator->getLocale())),
                    $done === null ? '' : CsvTable::text($done->getNote()),
                    $done === null ? '' : self::number($done->getCost()),
                    $first && $service->getUnspecifiedCosts() > 0 ? self::number($service->getUnspecifiedCosts()) : '',
                    CsvTable::text((string) $service->getWorkshop()?->getName()),
                    $first && $service->getSpentTime() > 0 ? self::number($service->getSpentTime()) : '',
                    $first ? CsvTable::text($service->getComment()) : '',
                ];
                $first = false;
            }
        }
    }

    private static function number(float $number, int $decimals = 2): string
    {
        return number_format($number, $decimals, ',', '');
    }

    private function yesOrNo(bool $yes): string
    {
        return $this->translator->trans($yes ? 'csv.yes' : 'csv.no');
    }
}
