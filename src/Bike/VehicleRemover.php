<?php

namespace App\Bike;

use App\Entity\Bike\Bike;
use App\Entity\Maintenance\Maintenance;
use App\Entity\MaintenanceTask\MaintenanceTask;
use App\Entity\Refueling\Refueling;
use App\Entity\Reminder\Reminder;
use App\Entity\Reminder\ReminderEvent;
use App\Entity\ServicePlan\PlanLine;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Deletes a vehicle together with everything that was recorded for it:
 * refuellings, maintenance entries and their tasks, reminders and what was
 * recorded for them, and the lines of its own service plan.
 *
 * The rows point at each other (the vehicle at its latest entries, each
 * refuelling at the one before it), so those links are let go of first and
 * the rows are deleted from the outside in. All of it happens, or none.
 */
final class VehicleRemover
{
    public function __construct(private EntityManagerInterface $entityManager, private string $picturesDirectory)
    {
    }

    /**
     * How much goes with the vehicle, to say so before it is deleted.
     *
     * @return array{refuelings: int, maintenances: int, reminders: int}
     */
    public function count(Bike $bike): array
    {
        return [
            'refuelings' => $bike->getRefuelings()->count(),
            'maintenances' => $bike->getMaintenances()->count(),
            'reminders' => $bike->getReminders()->count()
        ];
    }

    public function remove(Bike $bike): void
    {
        $id = $bike->getId();
        $picture = $bike->getOwnPictureFilename();

        $this->entityManager->wrapInTransaction(function () use ($id): void {
            $run = function (string $dql) use ($id): void {
                $this->entityManager->createQuery($dql)->setParameter('bike', $id, 'uuid')->execute();
            };

            $run('UPDATE ' . Bike::class . ' b SET b.lastRefueling = NULL, b.lastMaintenance = NULL WHERE b.id = :bike');
            $run('UPDATE ' . Refueling::class . ' r SET r.previousRefueling = NULL WHERE r.bike = :bike');

            $run('DELETE FROM ' . MaintenanceTask::class . ' t WHERE t.maintenance IN (SELECT m FROM ' . Maintenance::class . ' m WHERE m.bike = :bike)');
            $run('DELETE FROM ' . Maintenance::class . ' m WHERE m.bike = :bike');
            $run('DELETE FROM ' . Refueling::class . ' r WHERE r.bike = :bike');
            $run('DELETE FROM ' . ReminderEvent::class . ' e WHERE e.reminder IN (SELECT r FROM ' . Reminder::class . ' r WHERE r.bike = :bike)');
            $run('DELETE FROM ' . Reminder::class . ' r WHERE r.bike = :bike');
            $run('DELETE FROM ' . PlanLine::class . ' p WHERE p.bike = :bike');
            $run('DELETE FROM ' . Bike::class . ' b WHERE b.id = :bike');
        });

        // What is in memory was deleted behind its back.
        $this->entityManager->clear();
        $this->removePicture($picture);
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
