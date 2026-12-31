<?php
namespace App\Entity\ServicePlan;

class PlanLineCommand
{
    public $task;

    /** Repeat every this many kilometres; empty when only time counts. */
    public $distance;

    /** Repeat every this many months; empty when only distance counts. */
    public $months;

    /** Free text: oil grade, capacity, part number, torque. */
    public $notes;

    /** False on a vehicle's own line means "this task does not apply to this vehicle". */
    public $enabled = true;

    public static function fromPlanLine(PlanLine $line): self
    {
        $command = new self();
        $command->task = $line->getTask();
        $command->distance = $line->getDistance();
        $command->months = $line->getMonths();
        $command->notes = $line->getNotes();
        $command->enabled = $line->isEnabled();

        return $command;
    }
}
