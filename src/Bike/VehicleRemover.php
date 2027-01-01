<?php

namespace App\Bike;

use App\Entity\Bike\Bike;
use App\Entity\Maintenance\Maintenance;
use App\Entity\MaintenanceTask\MaintenanceTask;
use App\Entity\PumpStop\PumpPhoto;
use App\Entity\PumpStop\PumpStop;
use App\Entity\PumpStop\PumpTurn;
use App\Entity\Receipt\Receipt;
use App\Entity\Refueling\Refueling;
use App\Entity\Reminder\Reminder;
use App\Entity\Reminder\ReminderEvent;
use App\Entity\ServicePlan\PlanLine;
use App\Entity\Workshop\VehicleShare;
use App\PumpStop\PumpPhotoStore;
use App\Receipt\ReceiptStore;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Deletes a vehicle together with everything that was recorded for it:
 * refuellings, maintenance entries with their tasks and receipts, reminders and
 * what was recorded for them, the lines of its own service plan, and its being
 * shared with workshops.
 *
 * The rows point at each other (the vehicle at its latest entries, each
 * refuelling at the one before it), so those links are let go of first and
 * the rows are deleted from the outside in. All of it happens, or none.
 */
final class VehicleRemover
{
    public function __construct(private EntityManagerInterface $entityManager, private ReceiptStore $receipts, private PumpPhotoStore $photos, private string $picturesDirectory)
    {
    }

    /**
     * How much goes with the vehicle, to say so before it is deleted.
     *
     * @return array{refuelings: int, maintenances: int, receipts: int, reminders: int}
     */
    public function count(Bike $bike): array
    {
        return [
            'refuelings' => $bike->getRefuelings()->count(),
            'maintenances' => $bike->getMaintenances()->count(),
            'receipts' => count($this->receiptsOf($bike)),
            'reminders' => $bike->getReminders()->count()
        ];
    }

    public function remove(Bike $bike): void
    {
        $id = $bike->getId();
        $picture = $bike->getOwnPictureFilename();
        $receipts = $this->receiptsOf($bike);
        $stops = $this->stopsOfNoOther($bike);
        $photos = array_merge(...array_map(static fn (PumpStop $stop): array => $stop->getPhotos()->getValues(), array_values($stops)));

        $this->entityManager->wrapInTransaction(function () use ($id, $stops): void {
            $run = function (string $dql) use ($id): void {
                $this->entityManager->createQuery($dql)->setParameter('bike', $id, 'uuid')->execute();
            };

            foreach ($stops as $stop) {
                foreach ([PumpPhoto::class . ' p WHERE p.stop', PumpTurn::class . ' t WHERE t.stop', PumpStop::class . ' s WHERE s.id'] as $what) {
                    $this->entityManager->createQuery('DELETE FROM ' . $what . ' = :stop')->setParameter('stop', $stop->getId(), 'uuid')->execute();
                }
            }
            $run('UPDATE ' . PumpTurn::class . ' t SET t.bike = NULL, t.refueling = NULL WHERE t.bike = :bike');

            $run('UPDATE ' . Bike::class . ' b SET b.lastRefueling = NULL, b.lastMaintenance = NULL WHERE b.id = :bike');
            $run('UPDATE ' . Refueling::class . ' r SET r.previousRefueling = NULL WHERE r.bike = :bike');

            $run('DELETE FROM ' . Receipt::class . ' r WHERE r.maintenance IN (SELECT m FROM ' . Maintenance::class . ' m WHERE m.bike = :bike)');
            $run('DELETE FROM ' . MaintenanceTask::class . ' t WHERE t.maintenance IN (SELECT m FROM ' . Maintenance::class . ' m WHERE m.bike = :bike)');
            $run('DELETE FROM ' . Maintenance::class . ' m WHERE m.bike = :bike');
            $run('DELETE FROM ' . Refueling::class . ' r WHERE r.bike = :bike');
            $run('DELETE FROM ' . ReminderEvent::class . ' e WHERE e.reminder IN (SELECT r FROM ' . Reminder::class . ' r WHERE r.bike = :bike)');
            $run('DELETE FROM ' . Reminder::class . ' r WHERE r.bike = :bike');
            $run('DELETE FROM ' . PlanLine::class . ' p WHERE p.bike = :bike');
            $run('DELETE FROM ' . VehicleShare::class . ' s WHERE s.bike = :bike');
            $run('DELETE FROM ' . Bike::class . ' b WHERE b.id = :bike');
        });

        // What is in memory was deleted behind its back.
        $this->entityManager->clear();
        $this->removePicture($picture);
        $this->receipts->discard($receipts);
        $this->photos->discard($photos);
    }

    /**
     * Stops at a pump that were for this vehicle only, apart from those of
     * other people. The others stay, without this vehicle.
     *
     * @return PumpStop[]
     */
    private function stopsOfNoOther(Bike $bike): array
    {
        $stops = $this->entityManager->createQuery('SELECT s FROM ' . PumpStop::class . ' s WHERE s.id IN (SELECT IDENTITY(t.stop) FROM ' . PumpTurn::class . ' t WHERE t.bike = :bike)')
            ->setParameter('bike', $bike->getId(), 'uuid')
            ->getResult();

        return array_filter($stops, static function (PumpStop $stop) use ($bike): bool {
            foreach ($stop->getOwnTurns() as $turn) {
                if ($turn->getBike() !== null && $turn->getBike() !== $bike) {
                    return false;
                }
            }

            return true;
        });
    }

    /**
     * @return Receipt[]
     */
    private function receiptsOf(Bike $bike): array
    {
        return $this->entityManager->createQuery('SELECT r FROM ' . Receipt::class . ' r JOIN r.maintenance m WHERE m.bike = :bike')
            ->setParameter('bike', $bike->getId(), 'uuid')
            ->getResult();
    }

    /**
     * Deletes a picture that was uploaded for a vehicle and is no longer its picture.
     */
    public function removePicture(string $filename): void
    {
        $filename = basename(trim($filename));
        if ($filename === '' || $filename === '.' || $filename === '..') {
            return;
        }

        $path = rtrim($this->picturesDirectory, '/') . '/' . $filename;
        if (is_file($path)) {
            @unlink($path);
        }
    }
}
