<?php
namespace App\Entity\ServicePlan;

use App\Entity\Base\AggregateBase;
use App\Entity\Bike\Bike;
use App\Entity\Model\Model;
use App\Entity\Task\Task;
use App\Entity\User\User;
use Doctrine\ORM\Mapping as ORM;

/**
 * One line of a service plan: do this task every N km and/or every N months,
 * whichever comes first.
 *
 * A line belongs either to a model (the plan every vehicle of that model
 * starts with) or to one vehicle. A vehicle's own line for a task replaces the
 * model's line for that task; a switched-off one says the task does not apply
 * to that vehicle at all.
 *
 * @ORM\Entity(repositoryClass="App\Repository\ServicePlan\PlanLineRepository")
 * @ORM\Table(name="plan_line", uniqueConstraints={
 *     @ORM\UniqueConstraint(name="uniq_plan_line_model_task", columns={"model_id", "task_id"}),
 *     @ORM\UniqueConstraint(name="uniq_plan_line_bike_task", columns={"bike_id", "task_id"})
 * })
 */
class PlanLine extends AggregateBase
{
    /**
     *
     * @ORM\ManyToOne(targetEntity="App\Entity\Task\Task")
     * @ORM\JoinColumn(nullable=false)
     */
    private $task;

    /**
     *
     * @ORM\ManyToOne(targetEntity="App\Entity\Model\Model", inversedBy="planLines")
     * @ORM\JoinColumn(nullable=true)
     */
    private $model;

    /**
     *
     * @ORM\ManyToOne(targetEntity="App\Entity\Bike\Bike", inversedBy="planLines")
     * @ORM\JoinColumn(nullable=true)
     */
    private $bike;

    /**
     * Repeat every this many kilometres.
     *
     * @ORM\Column(type="integer", nullable=true)
     */
    private $distance;

    /**
     * Repeat every this many months.
     *
     * @ORM\Column(type="integer", nullable=true)
     */
    private $months;

    /**
     *
     * @ORM\Column(type="string", length=1024, nullable=true)
     */
    private $notes;

    /**
     *
     * @ORM\Column(type="boolean", options={"default": true})
     */
    private $enabled;

    /**
     *
     * @param PlanLineCommand $c
     * @param Model|Bike $owner
     * @param User $user
     */
    public function __construct(PlanLineCommand $c, $owner, User $user)
    {
        if (! $c->task instanceof Task) {
            throw new \InvalidArgumentException("A plan line needs a task.");
        }

        parent::__construct($user);
        $this->task = $c->task;

        if ($owner instanceof Model) {
            $this->model = $owner;
        } elseif ($owner instanceof Bike) {
            $this->bike = $owner;
        } else {
            throw new \InvalidArgumentException("A plan line belongs to a model or to a vehicle.");
        }

        $this->apply($c);
    }

    /**
     *
     * @param PlanLineCommand $c
     * @param User $user
     * @return PlanLine
     */
    public function update(PlanLineCommand $c, User $user): PlanLine
    {
        $this->apply($c);
        parent::updateBase($user);

        return $this;
    }

    public function getTask(): Task
    {
        return $this->task;
    }

    public function getModel(): ?Model
    {
        return $this->model;
    }

    public function getBike(): ?Bike
    {
        return $this->bike;
    }

    public function getDistance(): ?int
    {
        return $this->distance;
    }

    public function getMonths(): ?int
    {
        return $this->months;
    }

    public function getNotes(): string
    {
        return $this->notes ?? '';
    }

    public function isEnabled(): bool
    {
        return (bool) $this->enabled;
    }

    /**
     * True when the line can be followed: it is switched on and says how often.
     *
     * @return bool
     */
    public function isTracked(): bool
    {
        return $this->isEnabled() && ($this->distance !== null || $this->months !== null);
    }

    private function apply(PlanLineCommand $c): void
    {
        $distance = self::positiveOrNull($c->distance);
        $months = self::positiveOrNull($c->months);
        $enabled = (bool) $c->enabled;

        if ($enabled && $distance === null && $months === null) {
            throw new \InvalidArgumentException("A plan line needs a distance, a number of months, or both.");
        }

        if (! $enabled && $this->bike === null) {
            throw new \InvalidArgumentException("Only a vehicle's own line can be switched off; remove the line from the model instead.");
        }

        $notes = trim((string) $c->notes);

        $this->distance = $distance;
        $this->months = $months;
        $this->notes = $notes === '' ? null : $notes;
        $this->enabled = $enabled;
    }

    private static function positiveOrNull($value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $value = (int) $value;
        if ($value < 0) {
            throw new \InvalidArgumentException("An interval can't be negative.");
        }

        return $value === 0 ? null : $value;
    }
}
