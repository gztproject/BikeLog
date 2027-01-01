<?php
namespace App\Entity\Bike;

use Doctrine\ORM\Mapping as ORM;
use App\Bike\VehicleColour;
use App\Entity\Base\AggregateBase;
use App\Due\PlanStatusCalculator;
use App\Entity\Component\Component;
use App\Entity\Maintenance\CreateMaintenanceCommand;
use App\Entity\Maintenance\Maintenance;
use App\Entity\Model\Model;
use App\Entity\Refueling\CreateRefuelingCommand;
use App\Entity\Refueling\Refueling;
use App\Entity\Reminder\Reminder;
use App\Entity\Reminder\ReminderCommand;
use App\Entity\ServicePlan\PlanLine;
use App\Entity\ServicePlan\PlanLineCommand;
use App\Entity\Task\Task;
use App\Entity\User\User;
use App\Entity\Workshop\Workshop;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;

/**
 *
 * @ORM\Entity(repositoryClass="App\Repository\Bike\BikeRepository")
 */
class Bike extends AggregateBase
{
    public const KIND_MOTORCYCLE = 'motorcycle';

    public const KIND_CAR = 'car';

    public const KINDS = [self::KIND_MOTORCYCLE, self::KIND_CAR];

    private const MINIMUM_REFUELING_SAMPLE_LITERS = 3.0;

    private const MINIMUM_REFUELING_SAMPLE_RATIO = 0.18;

    private const UPCOMING_SERVICE_LIMIT = 5;

    private const PERFORMANCE_UNDER_THRESHOLD = 0.85;

    private const PERFORMANCE_OVER_THRESHOLD = 1.15;

    private const AVERAGE_DAYS_PER_MONTH = 30.44;

    /**
     *
     * @ORM\ManyToOne(targetEntity="App\Entity\User\User", inversedBy="bikes")
     */
    private $owner;

    /**
     * The catalogue model this vehicle is one of. Optional: a vehicle kept
     * only for its fuel log does not need one.
     *
     * @ORM\ManyToOne(targetEntity="App\Entity\Model\Model")
     */
    private $model;

    /**
     * What kind of vehicle this is, one of the KIND_ constants.
     *
     * @ORM\Column(type="string", length=16, options={"default": "motorcycle"})
     */
    private $kind;

    /**
     *
     * @ORM\Column(type="string", length=255)
     */
    private $nickname;

    /**
     *
     * @ORM\Column(type="decimal", precision=8, scale=2)
     */
    private $purchasePrice;

    /**
     *
     * @ORM\Column(type="integer")
     */
    private $purchaseOdometer;

    /**
     *
     * @ORM\Column(type="date")
     */
    private $purchaseDate;

    /**
     *
     * @ORM\Column(type="integer")
     */
    private $year;

    /**
     * This vehicle's own plan lines: changes to the model's plan and extras.
     *
     * @ORM\OneToMany(targetEntity="App\Entity\ServicePlan\PlanLine", mappedBy="bike")
     */
    private $planLines;

    /**
     * What to remember for this vehicle besides its service plan.
     *
     * @ORM\OneToMany(targetEntity="App\Entity\Reminder\Reminder", mappedBy="bike")
     */
    private $reminders;

    /**
     *
     * @ORM\Column(type="string", length=50)
     */
    private $vin;

    /**
     *
     * @ORM\OneToMany(targetEntity="App\Entity\Maintenance\Maintenance", mappedBy="bike")
     */
    private $maintenances;

    /**
     *
     * @ORM\OneToMany(targetEntity="App\Entity\Refueling\Refueling", mappedBy="bike", cascade={"persist"})
     */
    private $refuelings;

    /**
     *
     * @ORM\OneToOne(targetEntity="App\Entity\Refueling\Refueling")
     */
    private $lastRefueling;

    /**
     *
     * @ORM\Column(type="decimal", precision=5, scale=2, nullable=true)
     */
    private $fuelTankSize;

    /**
     *
     * @ORM\OneToOne(targetEntity="App\Entity\Maintenance\Maintenance")
     */
    private $lastMaintenance;

    /**
     *
     * @ORM\Column(type="string")
     */
    private $pictureFilename;

    /**
     * Which of the colours in VehicleColour is this vehicle's.
     *
     * @ORM\Column(type="smallint", options={"default": 1})
     */
    private $colour;
   
   
    /**
     *
     * @param CreateBikeCommand $c
     * @param User $user
     * @throws \Exception
     */
    public function __construct(CreateBikeCommand $c, User $user)
    {
        if ($user == null)
            throw new \Exception("Can't create entity without a user.");
        if ($c == null)
            throw new \Exception("Can't create entity without a command.");

        parent::__construct($user);
        $this->nickname = trim((string) ($c->nickname ?? ""));
        $this->model = $c->model;
        $this->kind = $c->kind ?? self::KIND_MOTORCYCLE;
        if (! in_array($this->kind, self::KINDS, true))
            throw new \Exception("Unknown kind of vehicle: " . $this->kind);
        if ($this->model == null && $this->nickname === "")
            throw new \Exception("A vehicle without a model needs a name.");
        $this->owner = $user;
        $this->purchasePrice = $c->purchasePrice;
        $this->purchaseDate = $c->purchaseDate;
        $this->year = $c->year;
        $this->planLines = new ArrayCollection();
        $this->reminders = new ArrayCollection();
        $this->vin = $c->vin ?? "";
        $this->purchaseOdometer = $c->purchaseOdometer;
        $this->fuelTankSize = $c->fuelTanksize;

        $this->maintenances = new ArrayCollection();
        $this->refuelings = new ArrayCollection();

        $this->pictureFilename = $c->pictureFilename ?? "";
        $this->colour = self::knownColour($c->colour ?? VehicleColour::next($user->getBikes()));
    }

    /**
     *
     * @param UpdateBikeCommand $c
     * @param User $user
     * @throws \Exception
     * @return Bike
     */
    public function update(UpdateBikeCommand $c, User $user): Bike
    {
        $kind = $c->kind ?? $this->kind;
        if (! in_array($kind, self::KINDS, true))
            throw new \InvalidArgumentException("Unknown kind of vehicle: " . $kind);

        $nickname = trim((string) ($c->nickname ?? ""));
        if ($c->model === null && $nickname === "")
            throw new \InvalidArgumentException("A vehicle without a model needs a name.");

        $purchaseOdometer = (int) $c->purchaseOdometer;
        $lowest = $this->getLowestRecordedOdometer();
        // What is recorded was checked against the reading at purchase; it stays at or above it.
        if ($purchaseOdometer !== (int) $this->purchaseOdometer && $lowest !== null && $purchaseOdometer > $lowest)
            throw new \InvalidArgumentException("The odometer at purchase (" . $purchaseOdometer . ") is above the lowest reading recorded (" . $lowest . ").");

        $this->colour = self::knownColour($c->colour ?? $this->colour);
        $this->nickname = $nickname;
        $this->kind = $kind;
        $this->model = $c->model;
        $this->purchasePrice = $c->purchasePrice;
        $this->purchaseOdometer = $purchaseOdometer;
        $this->purchaseDate = $c->purchaseDate;
        $this->year = $c->year;
        $this->vin = $c->vin ?? "";
        $this->fuelTankSize = $c->fuelTanksize;
        // A picture is replaced only when a new one was sent.
        if (trim((string) ($c->pictureFilename ?? "")) !== "")
            $this->pictureFilename = $c->pictureFilename;

        parent::updateBase($user);
        return $this;
    }

    /**
     * Adds one of this vehicle's own plan lines: a change to the model's line
     * for the same task, or an extra task the model's plan does not have.
     *
     * @param PlanLineCommand $c
     * @param User $user
     * @return PlanLine
     */
    public function createPlanLine(PlanLineCommand $c, User $user): PlanLine
    {
        if ($c->task instanceof Task && $this->getOwnPlanLineFor($c->task) !== null)
            throw new \Exception("This vehicle already has its own line for that task.");

        $line = new PlanLine($c, $this, $user);
        $this->planLines->add($line);
        return $line;
    }

    /**
     * Takes one of this vehicle's own lines out of its plan. The caller
     * removes it from the database.
     *
     * @param PlanLine $line
     */
    public function removePlanLine(PlanLine $line): void
    {
        $this->planLines->removeElement($line);
    }

    /**
     * Adds something to remember for this vehicle.
     *
     * @param ReminderCommand $c
     * @param User $user
     * @return Reminder
     */
    public function createReminder(ReminderCommand $c, User $user): Reminder
    {
        $reminder = new Reminder($c, $this, $user);
        $this->reminders->add($reminder);
        return $reminder;
    }

    /**
     * Takes a reminder off this vehicle. The caller removes it from the
     * database.
     *
     * @param Reminder $reminder
     */
    public function removeReminder(Reminder $reminder): void
    {
        $this->reminders->removeElement($reminder);
    }

    /**
     * Says what kind of vehicle this is and which catalogue model it follows.
     *
     * @param string $kind
     * @param Model|null $model
     * @param User $user
     * @return Bike
     */
    public function changeVehicle(string $kind, ?Model $model, User $user): Bike
    {
        if (! in_array($kind, self::KINDS, true))
            throw new \InvalidArgumentException("Unknown kind of vehicle: " . $kind);

        // The name came from the model so far; keep it when the model goes.
        if ($model === null && trim((string) $this->nickname) === "")
            $this->nickname = $this->getName();

        $this->kind = $kind;
        $this->model = $model;
        parent::updateBase($user);
        return $this;
    }

    /**
     *
     * @param CreateRefuelingCommand $c
     * @param User $user
     * @return Refueling
     */
    public function createRefueling(CreateRefuelingCommand $c, User $user): Refueling
    {
        $refueling = new Refueling($c, $this, $c->isNotBreakingContinuum ? $this->lastRefueling : null, $user);

        // Is this chronologically a newer refueling?
        if ($this->lastRefueling == null || ($refueling->getDate() >= $this->lastRefueling->getDate() && ! $c->isBefore($this->lastRefueling))) {
            if ($this->lastRefueling != null && $refueling->getOdometer() < $this->lastRefueling->getOdometer())
                throw new \Exception("New odometer state (" . $refueling->getOdometer() . ") is smaller 
											than the last known odometer state (" . $this->lastRefueling->getOdometer() . ").");
            $this->lastRefueling = $refueling;
        }
        $this->refuelings->add($refueling);
        return $refueling;
    }

    /**
     *
     * @param CreateMaintenanceCommand $c
     * @param User $user
     * @param Workshop|null $recordedBy the workshop, when it records this for the owner
     * @return Maintenance
     */
    public function createMaintenance(CreateMaintenanceCommand $c, User $user, ?Workshop $recordedBy = null): Maintenance
    {
        if (! $c->date instanceof DateTimeInterface)
            throw new \Exception("Can't create a maintenance without a date.");

        $minimumOdometer = $this->getOdometerBoundsOn($c->date)['min'];
        if ((int) ($c->odometer ?? 0) < $minimumOdometer)
            throw new \Exception("Maintenance odometer state (" . (int) ($c->odometer ?? 0) . ") is smaller 
											than the odometer state already recorded before that date (" . $minimumOdometer . ").");

        $maintenance = new Maintenance($c, $this, $user, $recordedBy);
        $this->maintenances->add($maintenance);
        $this->sortMaintenances();
        $this->maintenancesChanged();
        return $maintenance;
    }

    /**
     * Records a refuelling from a file. The caller has checked it against
     * the days around it, and puts it in its place among the others and
     * notes the latest one (RefuelingChain).
     */
    public function importRefueling(CreateRefuelingCommand $c, User $user): Refueling
    {
        $refueling = new Refueling($c, $this, null, $user);
        $this->refuelings->add($refueling);
        return $refueling;
    }

    /**
     * Records a service from a file. The caller has checked it against the
     * days around it. After the last one the caller calls
     * maintenancesChanged().
     */
    public function importMaintenance(CreateMaintenanceCommand $c, User $user): Maintenance
    {
        $maintenance = new Maintenance($c, $this, $user);
        $this->maintenances->add($maintenance);
        return $maintenance;
    }

    /**
     * Takes a refuelling off this vehicle. The caller puts the chain of the
     * remaining ones back in order (RefuelingChain) and removes the row.
     *
     * @param Refueling $refueling
     */
    public function removeRefueling(Refueling $refueling): void
    {
        $this->refuelings->removeElement($refueling);
    }

    /**
     * Notes which refuelling is the latest one, after the chain was put in
     * order. The odometer of the vehicle follows it.
     *
     * @param Refueling|null $last
     */
    public function refuelingsRelinked(?Refueling $last): void
    {
        $this->lastRefueling = $last;
    }

    /**
     * Takes a maintenance entry off this vehicle. The caller removes it, and
     * its tasks, from the database.
     *
     * @param Maintenance $maintenance
     */
    public function removeMaintenance(Maintenance $maintenance): void
    {
        $this->maintenances->removeElement($maintenance);
        $this->maintenancesChanged();
    }

    /**
     * Works out again which maintenance entry is the latest one, after one
     * was corrected or removed.
     */
    public function maintenancesChanged(): void
    {
        $latest = null;
        foreach ($this->maintenances as $m) {
            if ($latest === null || [$m->getDate()->format('Y-m-d'), $m->getOdometer()] >= [$latest->getDate()->format('Y-m-d'), $latest->getOdometer()])
                $latest = $m;
        }
        $this->lastMaintenance = $latest;
    }

    /*
     * ===============================
     * Getters
     * ===============================
     */

    /**
     *
     * @return string|NULL
     */
    public function getNickname(): ?string
    {
        return $this->nickname;
    }

    /**
     *
     * @return string|NULL
     */
    public function getName(): ?string
    {
        if (trim((string) $this->getNickname()) == "" && $this->model != null)
            return trim($this->model->getName() . " " . $this->model->getAlterName());

        return $this->getNickname();
    }

    /**
     *
     * @return Model|NULL
     */
    public function getModel(): ?Model
    {
        return $this->model;
    }

    /**
     *
     * @return string one of the KIND_ constants
     */
    public function getKind(): string
    {
        return $this->kind ?? self::KIND_MOTORCYCLE;
    }

    /**
     *
     * @return int one of the keys of VehicleColour::NAMES
     */
    public function getColour(): int
    {
        return (int) $this->colour;
    }

    private static function knownColour($colour): int
    {
        if (! isset(VehicleColour::NAMES[(int) $colour]))
            throw new \InvalidArgumentException("Unknown colour of a vehicle: " . $colour);

        return (int) $colour;
    }

    /**
     * The manufacturer's name, when the vehicle follows a catalogue model.
     *
     * @return string|NULL
     */
    public function getManufacturerName(): ?string
    {
        return $this->model?->getManufacturer()->getName();
    }

    /**
     *
     * @return User
     */
    public function getOwner(): User
    {
        return $this->owner;
    }

    /**
     *
     * @return float
     */
    public function getPurchasePrice(): float
    {
        return $this->purchasePrice;
    }

    /**
     *
     * @return DateTime
     */
    public function getPurchaseDate(): DateTime
    {
        return $this->purchaseDate;
    }

    /**
     *
     * @return int
     */
    public function getYear(): int
    {
        return $this->year;
    }

    /**
     * This vehicle's own plan lines only.
     *
     * @return Collection
     */
    public function getPlanLines(): Collection
    {
        return $this->planLines;
    }

    /**
     *
     * @param Task $task
     * @return PlanLine|NULL
     */
    public function getOwnPlanLineFor(Task $task): ?PlanLine
    {
        foreach ($this->planLines as $line) {
            if ($line->getTask()->getId()->equals($task->getId()))
                return $line;
        }
        return null;
    }

    /**
     * The plan this vehicle follows: the model's lines, with this vehicle's
     * own line replacing the model's one for the same task, plus the tasks
     * only this vehicle has.
     *
     * Each entry has: task, line (the one in force), modelLine, ownLine,
     * source ('model' or 'bike') and enabled (false when this vehicle has
     * switched the task off).
     *
     * @return array
     */
    public function getServicePlan(): array
    {
        $entries = [];

        if ($this->model !== null) {
            foreach ($this->model->getPlanLines() as $modelLine) {
                $entries[$modelLine->getTask()->getId()->toString()] = [
                    'task' => $modelLine->getTask(),
                    'line' => $modelLine,
                    'modelLine' => $modelLine,
                    'ownLine' => null,
                    'source' => 'model',
                    'enabled' => true,
                ];
            }
        }

        foreach ($this->planLines as $ownLine) {
            $taskId = $ownLine->getTask()->getId()->toString();
            $entries[$taskId] = [
                'task' => $ownLine->getTask(),
                'line' => $ownLine,
                'modelLine' => $entries[$taskId]['modelLine'] ?? null,
                'ownLine' => $ownLine,
                'source' => 'bike',
                'enabled' => $ownLine->isEnabled(),
            ];
        }

        return array_values($entries);
    }

    /**
     * The plan lines in force for this vehicle that are actually followed.
     *
     * @return PlanLine[]
     */
    public function getTrackedPlanLines(): array
    {
        $lines = [];
        foreach ($this->getServicePlan() as $entry) {
            if ($entry['line']->isTracked())
                $lines[] = $entry['line'];
        }
        return $lines;
    }

    /**
     *
     * @return string
     */
    public function getVin(): string
    {
        return $this->vin;
    }

    /**
     *
     * @return Collection
     */
    public function getMaintenances(): Collection
    {
        $this->sortMaintenances();
        return $this->maintenances;
    }

    /**
     *
     * @return Collection
     */
    public function getFilteredMaintenances(?Workshop $workshop): Collection
    {
        $this->sortMaintenances();
        if ($workshop == null)
            return $this->maintenances;

        return $this->maintenances->filter(function ($m) use ($workshop) {
            return $m->getWorkshop() == $workshop;
        });
    }

    /**
     *
     * @return Refueling|NULL
     */
    public function getLastRefueling(): ?Refueling
    {
        return $this->lastRefueling;
    }

    /**
     *
     * @return Maintenance|NULL
     */
    public function getLastMaintenance(): ?Maintenance
    {
        return $this->lastMaintenance;
    }

    /**
     *
     * @return int
     */
    public function getOdometer(): int
    {
        $highestMaintenanceOdometer = 0;
        foreach ($this->maintenances as $m) {
            $highestMaintenanceOdometer = max($highestMaintenanceOdometer, $m->getOdometer());
        }

        return max($this->getPurchaseOdometer(), $this->getLastRefueling() != null ? $this->getLastRefueling()->getOdometer() : 0, $highestMaintenanceOdometer);
    }

    /**
     * Returns the highest odometer state recorded on or before the given day.
     *
     * @param DateTimeInterface $date
     * @return int
     */
    public function getHighestOdometerUntil(DateTimeInterface $date): int
    {
        $day = $date->format('Y-m-d');
        $highest = $this->getPurchaseOdometer();

        foreach ($this->maintenances as $m) {
            if ($m->getDate()->format('Y-m-d') <= $day)
                $highest = max($highest, $m->getOdometer());
        }

        foreach ($this->refuelings as $r) {
            if ($r->getDate()->format('Y-m-d') <= $day)
                $highest = max($highest, $r->getOdometer());
        }

        return $highest;
    }

    /**
     * The refuellings in the order they happened: by day, and by odometer
     * within a day, since a form records the day only.
     *
     * @return Refueling[]
     */
    public function getRefuelingsInOrder(): array
    {
        $ordered = $this->refuelings->toArray();
        usort($ordered, static function (Refueling $a, Refueling $b): int {
            return [$a->getDate()->format('Y-m-d'), $a->getOdometer(), $a->getDate()->getTimestamp(), $a->getCreatedOn()->getTimestamp(), (string) $a->getId()]
                <=> [$b->getDate()->format('Y-m-d'), $b->getOdometer(), $b->getDate()->getTimestamp(), $b->getCreatedOn()->getTimestamp(), (string) $b->getId()];
        });

        return $ordered;
    }

    /**
     * Between which readings the odometer of an entry on the given day has
     * to lie, going by what is recorded on the days before and after it.
     * Entries of the same day say nothing: their order within the day is not
     * recorded. The entry that is being corrected is left out.
     *
     * @param DateTimeInterface $date
     * @param Refueling|Maintenance|null $except
     * @return array{min: int, minDate: ?DateTimeInterface, max: ?int, maxDate: ?DateTimeInterface}
     */
    public function getOdometerBoundsOn(DateTimeInterface $date, ?object $except = null): array
    {
        $day = $date->format('Y-m-d');
        $bounds = [
            'min' => $this->getPurchaseOdometer(),
            'minDate' => null,
            'max' => null,
            'maxDate' => null
        ];

        foreach ([$this->maintenances, $this->refuelings] as $entries) {
            foreach ($entries as $entry) {
                if ($entry === $except)
                    continue;

                $entryDay = $entry->getDate()->format('Y-m-d');
                if ($entryDay < $day && $entry->getOdometer() > $bounds['min']) {
                    $bounds['min'] = $entry->getOdometer();
                    $bounds['minDate'] = $entry->getDate();
                }
                if ($entryDay > $day && ($bounds['max'] === null || $entry->getOdometer() < $bounds['max'])) {
                    $bounds['max'] = $entry->getOdometer();
                    $bounds['maxDate'] = $entry->getDate();
                }
            }
        }

        return $bounds;
    }

    /**
     * The lowest odometer reading among the entries, or null without any.
     *
     * @return int|null
     */
    public function getLowestRecordedOdometer(): ?int
    {
        $lowest = null;
        foreach ([$this->maintenances, $this->refuelings] as $entries) {
            foreach ($entries as $entry) {
                if ($lowest === null || $entry->getOdometer() < $lowest)
                    $lowest = $entry->getOdometer();
            }
        }

        return $lowest;
    }

    /**
     *
     * @return int
     */
    public function getPurchaseOdometer(): int
    {
        return $this->purchaseOdometer;
    }

    /**
     *
     * @return int
     */
    public function getTotalDistance(): int
    {
        return $this->getOdometer() - $this->getPurchaseOdometer();
    }

    /**
     *
     * @return Collection
     */
    public function getRefuelings(): Collection
    {
        return $this->refuelings;
    }

    /**
     *
     * @return string
     */
    public function getOwnPictureFilename(): string
    {
        return trim((string) $this->pictureFilename);
    }

    /**
     * The tank size entered for this vehicle, not the one of its model.
     *
     * @return float|null
     */
    public function getOwnFuelTankSize(): ?float
    {
        return $this->fuelTankSize === null ? null : (float) $this->fuelTankSize;
    }

    /**
     * Whether there is a photo of this vehicle or of its model.
     *
     * @return bool
     */
    public function hasPicture(): bool
    {
        return $this->getOwnPictureFilename() !== "" || ($this->model != null && $this->model->hasPicture());
    }

    /**
     * The picture to show: the one of this vehicle, of its model, or none.
     *
     * @return string
     */
    public function getPictureFilename(): string
    {
        if (trim($this->pictureFilename) == "")
            return $this->model != null ? $this->model->getPictureFilename() : "img/No_motorcycle.png";
        return "uploads/bikes/" . $this->pictureFilename;
    }

    /**
     * Returns odometer state when a task was last executed.
     *
     * @param Task $task
     * @return int odometer
     */
    public function getLastTaskOdometer(Task $task): int
    {
        $last = 0;
        foreach ($this->maintenances as $m) {
            if ($m->hasTask($task) && $m->getOdometer() > $last)
                $last = $m->getOdometer();
        }
        return $last;
    }
    
    /**
     * Returns odometer state when a task was last executed.
     *
     * @param Task $task
     * @return int odometer
     */
    public function getLastTaskDate(Task $task): int
    {
        $last = 0;
        foreach ($this->maintenances as $m) {
            if ($m->hasTask($task) && $m->getDateInt() > $last)
                $last = $m->getDateInt();
        }
        return $last;
    }

    /**
     *
     * @return float
     */
    public function getFuelTankSize(): float
    {
        // Decimal columns come back as strings, and "0.00" is not an empty string.
        if ((float) $this->fuelTankSize > 0)
            return (float) $this->fuelTankSize;
        return $this->model != null ? $this->model->getFuelTankSize() : 0.0;
    }

    /**
     *
     * @return float
     */
    public function getNumberOfRefuelings(): float
    {
        return $this->calculateRefuelingStats()["numberOfRefuelings"];
    }

    /**
     *
     * @return float
     */
    public function getTotalFuelQuantity(): float
    {
        return $this->calculateRefuelingStats()["totalFuelQuantity"];
    }

    /**
     *
     * @return float
     */
    public function getTotalFuelPrice(): float
    {
        return $this->calculateRefuelingStats()["totalFuelPrice"];
    }

    /**
     * How many refuellings are left out of the costs, because what they came
     * to in euros is not entered yet.
     *
     * @return array<string, int> by the currency they were paid in
     */
    public function getRefuelingsWithoutEuros(): array
    {
        return $this->calculateRefuelingStats()["withoutEuros"];
    }

    /**
     *
     * @return float
     */
    public function getAverageConsumption(): float
    {
        return $this->calculateRefuelingStats()["averageConsumption"];
    }

    /**
     *
     * @return float
     */
    public function getAverageRange(): float
    {
        return $this->calculateRefuelingStats()["averageRange"];
    }

    /**
     *
     * @return int
     */
    public function getQualifiedRefuelings(): int
    {
        return $this->calculateRefuelingStats()["qualifiedRefuelings"];
    }

    /**
     *
     * @return float
     */
    public function getRefuelingSampleThreshold(): float
    {
        return $this->calculateRefuelingStats()["minimumFuelQuantity"];
    }

    /**
     *
     * @return array
     */
    public function getRefuelingStatistics(): array
    {
        return $this->calculateRefuelingStats();
    }
    
    /**
     *
     * @return float
     */
    public function getNumberOfMaintenances(): float
    {
        return $this->calculateMaintenances()["numberOfMaintenances"];
    }
    
    /**
     *
     * @return float
     */
    public function getTotalTimeSpent(): float
    {
        return $this->calculateMaintenances()["totalTimeSpent"];
    }
    
    /**
     *
     * @return float
     */
    public function getTotalMaintenanceCosts(): float
    {
        return $this->calculateMaintenances()["totalCosts"];
    }

    /**
     * Every reminder of this vehicle, finished ones included.
     *
     * @return Collection|Reminder[]
     */
    public function getReminders(): Collection
    {
        return $this->reminders;
    }

    /**
     * What was paid when reminders were done: registration, insurance,
     * inspections and the like.
     *
     * @return float
     */
    public function getTotalOtherCosts(): float
    {
        $total = 0.0;
        foreach ($this->reminders as $reminder) {
            $total += $reminder->getTotalCost();
        }
        return round($total, 2);
    }

    /**
     * Everything this vehicle has cost to run: fuel, maintenance and the
     * costs recorded with reminders. The purchase price is not part of it.
     *
     * @return float
     */
    public function getTotalRunningCosts(): float
    {
        return round($this->getTotalFuelPrice() + $this->getTotalMaintenanceCosts() + $this->getTotalOtherCosts(), 2);
    }

    /**
     * Where every followed task of the service plan stands today.
     *
     * @see PlanStatusCalculator for how a status is worked out
     * @return array
     */
    public function getServiceStatuses(): array
    {
        return PlanStatusCalculator::statusesFor($this);
    }

    /**
     * The tasks that come up next, the most urgent first.
     *
     * @return array
     */
    public function getUpcomingServiceEvents(): array
    {
        return array_slice(PlanStatusCalculator::sortByUrgency($this->getServiceStatuses()), 0, self::UPCOMING_SERVICE_LIMIT);
    }

    /**
     * The tasks that are overdue or due soon, the most urgent first.
     *
     * @return array
     */
    public function getServiceAlerts(): array
    {
        return array_values(array_filter(
            PlanStatusCalculator::sortByUrgency($this->getServiceStatuses()),
            static fn (array $status): bool => $status['status'] !== PlanStatusCalculator::STATUS_OK
        ));
    }

    /**
     * Service history and plan adherence, one entry per component that this
     * vehicle's plan or history mentions.
     *
     * @return array
     */
    public function getComponentStatistics(): array
    {
        $planLinesByTaskId = [];
        foreach ($this->getTrackedPlanLines() as $planLine) {
            $planLinesByTaskId[$planLine->getTask()->getId()->toString()] = $planLine;
        }

        $serviceStatusesByTaskId = [];
        foreach ($this->getServiceStatuses() as $status) {
            $serviceStatusesByTaskId[$status['task']->getId()->toString()] = $status;
        }

        $components = [];
        foreach ($this->getRelevantComponentTasks() as $task) {
            $component = $task->getComponent();

            if ($component == null) {
                continue;
            }

            $componentId = $component->getId()->toString();
            if (! array_key_exists($componentId, $components)) {
                $components[$componentId] = [
                    'component' => $component,
                    'name' => $component->getName(),
                    'taskStats' => [],
                ];
            }

            $taskId = $task->getId()->toString();
            $components[$componentId]['taskStats'][] = $this->buildComponentTaskStatistic(
                $task,
                $planLinesByTaskId[$taskId] ?? null,
                $serviceStatusesByTaskId[$taskId] ?? null
            );
        }

        foreach ($components as $componentId => $componentStatistics) {
            $history = $this->getComponentMaintenanceHistory($componentStatistics['component']);
            $historyForAverage = $history;
            usort($historyForAverage, [$this, 'compareMaintenanceHistoryAscending']);

            $trackedTaskCount = 0;
            $alertCount = 0;
            $underperformerCount = 0;
            $overperformerCount = 0;
            $onTargetCount = 0;

            foreach ($componentStatistics['taskStats'] as $taskStat) {
                if ($taskStat['planLine'] != null) {
                    $trackedTaskCount++;
                }

                if (($taskStat['serviceStatus']['status'] ?? 'ok') !== 'ok') {
                    $alertCount++;
                }

                switch ($taskStat['performanceKey']) {
                    case 'underperforming':
                        $underperformerCount++;
                        break;
                    case 'overperforming':
                        $overperformerCount++;
                        break;
                    case 'on_target':
                        $onTargetCount++;
                        break;
                }
            }

            usort($componentStatistics['taskStats'], [$this, 'compareComponentTaskStatistics']);

            $lastService = $history[0] ?? null;
            $components[$componentId] = array_merge($componentStatistics, [
                'serviceHistory' => $history,
                'servicesRecorded' => count($history),
                'trackedTaskCount' => $trackedTaskCount,
                'alertCount' => $alertCount,
                'underperformerCount' => $underperformerCount,
                'overperformerCount' => $overperformerCount,
                'onTargetCount' => $onTargetCount,
                'lastServiceDate' => $lastService['date'] ?? null,
                'lastServiceOdometer' => $lastService['odometer'] ?? null,
                'averageDistanceBetweenServices' => $this->calculateAverageDistanceBetweenEvents($historyForAverage),
                'averageDaysBetweenServices' => $this->calculateAverageDaysBetweenEvents($historyForAverage),
                'status' => $this->resolveComponentStatus($alertCount, $underperformerCount, $trackedTaskCount),
            ]);
        }

        $componentStatistics = array_values($components);
        usort($componentStatistics, [$this, 'compareComponentStatistics']);

        return $componentStatistics;
    }

    /**
     * The average consumption is all litres that were measured over all the
     * kilometres they took, so a long trip weighs more than a short one.
     *
     * @return array
     */
    private function calculateRefuelingStats(): array
    {
        $n = 0;
        $nMeasured = 0;
        $measuredFuel = 0.0;
        $measuredDistance = 0;
        $fuelAccu = 0;
        $priceAccu = 0;
        $withoutEuros = [];

        foreach ($this->refuelings as $r) {
            $distance = $r->getMeasuredDistance();
            if ($distance !== null) {
                $nMeasured ++;
                $measuredFuel += $r->getMeasuredFuel();
                $measuredDistance += $distance;
            }
            $n ++;
            $fuelAccu += $r->getFuelQuantity();
            if ($r->getPrice() === null) {
                $withoutEuros[$r->getPaidCurrency()] = ($withoutEuros[$r->getPaidCurrency()] ?? 0) + 1;
            }
            $priceAccu += $r->getPrice() ?? 0;
        }
        $avgCons = $measuredDistance > 0 ? ($measuredFuel / $measuredDistance * 100) : 0;
        $range = $avgCons > 0 ? (($this->getFuelTankSize() / $avgCons) * 100) : 0;
        return [
            "numberOfRefuelings" => $n,
            "totalFuelQuantity" => $fuelAccu,
            "totalFuelPrice" => $priceAccu,
            "withoutEuros" => $withoutEuros,
            "averageConsumption" => $avgCons,
            "averageRange" => $range,
            "qualifiedRefuelings" => $nMeasured,
            "minimumFuelQuantity" => $this->getMinimumUsefulRefuelingQuantity(),
        ];
        // $this->numberOfRefuelings = $n;
        // $this->totalFuelQuantity = $fuelAccu;
        // $this->totalFuelPrice = $priceAccu;
        // $this->averageConsumption = $consAccu / $n;
    }
    
    /**
     *
     * @return array
     */
    private function calculateMaintenances(): array
    {
        $n = 0;        
        $timeAccu = 0;
        $costAccu = 0;
        foreach ($this->maintenances as $m) {            
            $n ++;
            $timeAccu += $m->getSpentTime();
            $costAccu += $m->getTotalCost();
        }        
        return [
            "numberOfMaintenances" => $n,
            "totalTimeSpent" => $timeAccu,
            "totalCosts" => $costAccu,
        ];
    }

    /**
     *
     * @return float
     */
    private function getMinimumUsefulRefuelingQuantity(): float
    {
        $threshold = max(
            self::MINIMUM_REFUELING_SAMPLE_LITERS,
            $this->getFuelTankSize() * self::MINIMUM_REFUELING_SAMPLE_RATIO
        );

        return round($threshold, 2);
    }

    /**
     * The tasks worth showing per component: the followed ones and the ones
     * that were ever done on this vehicle.
     *
     * @return array
     */
    private function getRelevantComponentTasks(): array
    {
        $tasks = [];

        foreach ($this->getTrackedPlanLines() as $planLine) {
            $task = $planLine->getTask();
            if ($task->getComponent() == null) {
                continue;
            }

            $tasks[$task->getId()->toString()] = $task;
        }

        foreach ($this->maintenances as $maintenance) {
            foreach ($maintenance->getMaintenanceTasks() as $maintenanceTask) {
                $task = $maintenanceTask->getTask();
                if ($task?->getComponent() == null) {
                    continue;
                }

                $tasks[$task->getId()->toString()] = $task;
            }
        }

        $taskList = array_values($tasks);
        usort($taskList, static function (Task $left, Task $right): int {
            $leftComponent = $left->getComponent()?->getName() ?? '';
            $rightComponent = $right->getComponent()?->getName() ?? '';

            if ($leftComponent !== $rightComponent) {
                return strcmp($leftComponent, $rightComponent);
            }

            return strcmp($left->getName(), $right->getName());
        });

        return $taskList;
    }

    /**
     *
     * @param Task $task
     * @param PlanLine|null $planLine
     * @param array|null $serviceStatus
     * @return array
     */
    private function buildComponentTaskStatistic(Task $task, ?PlanLine $planLine, ?array $serviceStatus): array
    {
        $history = $this->getTaskMaintenanceHistory($task);
        $averageDistance = $this->calculateAverageDistanceBetweenEvents($history);
        $averageDays = $this->calculateAverageDaysBetweenEvents($history);
        $performance = $this->resolveTaskPerformance($planLine, $averageDistance, $averageDays);
        $lastService = empty($history) ? null : $history[count($history) - 1];

        return [
            'task' => $task,
            'planLine' => $planLine,
            'serviceStatus' => $serviceStatus,
            'servicesRecorded' => count($history),
            'lastServiceDate' => $lastService['date'] ?? null,
            'lastServiceOdometer' => $lastService['odometer'] ?? null,
            'averageDistanceBetweenServices' => $averageDistance,
            'averageDaysBetweenServices' => $averageDays,
            'performanceKey' => $performance['key'],
            'performanceTone' => $performance['tone'],
            'performanceRatio' => $performance['ratio'],
            'actualIntervalValue' => $performance['actualValue'],
            'actualIntervalUnit' => $performance['actualUnit'],
        ];
    }

    /**
     *
     * @param Task $task
     * @return array
     */
    private function getTaskMaintenanceHistory(Task $task): array
    {
        $history = [];

        foreach ($this->maintenances as $maintenance) {
            $matched = false;
            $taskCost = 0.0;

            foreach ($maintenance->getMaintenanceTasks() as $maintenanceTask) {
                if ($maintenanceTask->getTask() != $task) {
                    continue;
                }

                $matched = true;
                $taskCost += $maintenanceTask->getCost();
            }

            if (! $matched) {
                continue;
            }

            $history[] = [
                'maintenance' => $maintenance,
                'date' => DateTimeImmutable::createFromInterface($maintenance->getDate()),
                'odometer' => $maintenance->getOdometer(),
                'cost' => $taskCost,
            ];
        }

        usort($history, [$this, 'compareMaintenanceHistoryAscending']);

        return $history;
    }

    /**
     *
     * @param Component $component
     * @return array
     */
    private function getComponentMaintenanceHistory(Component $component): array
    {
        $history = [];

        foreach ($this->maintenances as $maintenance) {
            $tasks = [];
            $taskCost = 0.0;

            foreach ($maintenance->getMaintenanceTasks() as $maintenanceTask) {
                $task = $maintenanceTask->getTask();
                if ($task?->getComponent() != $component) {
                    continue;
                }

                $tasks[$task->getId()->toString()] = $task;
                $taskCost += $maintenanceTask->getCost();
            }

            if (empty($tasks)) {
                continue;
            }

            $history[] = [
                'maintenance' => $maintenance,
                'date' => DateTimeImmutable::createFromInterface($maintenance->getDate()),
                'dateString' => $maintenance->getDateString(),
                'odometer' => $maintenance->getOdometer(),
                'tasks' => array_values($tasks),
                'taskCost' => $taskCost,
            ];
        }

        usort($history, [$this, 'compareMaintenanceHistoryDescending']);

        return $history;
    }

    /**
     *
     * @param array $events
     * @return float|null
     */
    private function calculateAverageDistanceBetweenEvents(array $events): ?float
    {
        if (count($events) < 2) {
            return null;
        }

        $distanceAccumulator = 0;
        $intervalCount = 0;
        $previousEvent = null;

        foreach ($events as $event) {
            if ($previousEvent != null) {
                $distanceAccumulator += max(0, $event['odometer'] - $previousEvent['odometer']);
                $intervalCount++;
            }

            $previousEvent = $event;
        }

        if ($intervalCount === 0) {
            return null;
        }

        return $distanceAccumulator / $intervalCount;
    }

    /**
     *
     * @param array $events
     * @return int|null
     */
    private function calculateAverageDaysBetweenEvents(array $events): ?int
    {
        if (count($events) < 2) {
            return null;
        }

        $daysAccumulator = 0;
        $intervalCount = 0;
        $previousEvent = null;

        foreach ($events as $event) {
            if ($previousEvent != null) {
                $daysAccumulator += (int) $previousEvent['date']->diff($event['date'])->format('%a');
                $intervalCount++;
            }

            $previousEvent = $event;
        }

        if ($intervalCount === 0) {
            return null;
        }

        return (int) round($daysAccumulator / $intervalCount);
    }

    /**
     * Compares how often a task was really done with how often the plan asks
     * for it.
     *
     * A line with both a distance and a time limit is on time when either is
     * reached, so the unit that came closest to its limit is the one that
     * counts: an oil change after a year and only 2,000 km is not "too early".
     *
     * @param PlanLine|null $planLine
     * @param float|null $averageDistance
     * @param int|null $averageDays
     * @return array
     */
    private function resolveTaskPerformance(?PlanLine $planLine, ?float $averageDistance, ?int $averageDays): array
    {
        if ($planLine == null || ! $planLine->isTracked()) {
            return [
                'key' => 'not_tracked',
                'tone' => 'info',
                'ratio' => null,
                'actualValue' => null,
                'actualUnit' => null,
            ];
        }

        $candidates = [];
        if ($planLine->getDistance() !== null && $averageDistance != null) {
            $candidates[] = [
                'ratio' => $averageDistance / $planLine->getDistance(),
                'actualValue' => $averageDistance,
                'actualUnit' => 'km',
            ];
        }
        if ($planLine->getMonths() !== null && $averageDays != null) {
            $candidates[] = [
                'ratio' => $averageDays / ($planLine->getMonths() * self::AVERAGE_DAYS_PER_MONTH),
                'actualValue' => $averageDays,
                'actualUnit' => 'days',
            ];
        }

        if (empty($candidates)) {
            return [
                'key' => 'not_enough_history',
                'tone' => 'info',
                'ratio' => null,
                'actualValue' => null,
                'actualUnit' => $planLine->getDistance() !== null ? 'km' : 'days',
            ];
        }

        usort($candidates, static fn (array $left, array $right): int => $right['ratio'] <=> $left['ratio']);
        $closest = $candidates[0];

        if ($closest['ratio'] < self::PERFORMANCE_UNDER_THRESHOLD) {
            return ['key' => 'underperforming', 'tone' => 'warning'] + $closest;
        }

        if ($closest['ratio'] > self::PERFORMANCE_OVER_THRESHOLD) {
            return ['key' => 'overperforming', 'tone' => 'ok'] + $closest;
        }

        return ['key' => 'on_target', 'tone' => 'info'] + $closest;
    }

    /**
     *
     * @param int $alertCount
     * @param int $underperformerCount
     * @param int $trackedTaskCount
     * @return string
     */
    private function resolveComponentStatus(int $alertCount, int $underperformerCount, int $trackedTaskCount): string
    {
        if ($alertCount > 0) {
            return 'warning';
        }

        if ($underperformerCount > 0) {
            return 'warning';
        }

        if ($trackedTaskCount === 0) {
            return 'info';
        }

        return 'ok';
    }

    /**
     *
     * @param array $left
     * @param array $right
     * @return int
     */
    private function compareComponentStatistics(array $left, array $right): int
    {
        $priority = [
            'warning' => 0,
            'info' => 1,
            'ok' => 2,
        ];

        $leftPriority = $priority[$left['status']] ?? 99;
        $rightPriority = $priority[$right['status']] ?? 99;

        if ($leftPriority !== $rightPriority) {
            return $leftPriority <=> $rightPriority;
        }

        if ($left['alertCount'] !== $right['alertCount']) {
            return $right['alertCount'] <=> $left['alertCount'];
        }

        return strcmp($left['name'], $right['name']);
    }

    /**
     *
     * @param array $left
     * @param array $right
     * @return int
     */
    private function compareComponentTaskStatistics(array $left, array $right): int
    {
        $leftStatus = $left['serviceStatus']['status'] ?? 'ok';
        $rightStatus = $right['serviceStatus']['status'] ?? 'ok';

        if ($leftStatus !== $rightStatus) {
            $priority = [
                'overdue' => 0,
                'warning' => 1,
                'ok' => 2,
            ];

            return ($priority[$leftStatus] ?? 99) <=> ($priority[$rightStatus] ?? 99);
        }

        return strcmp($left['task']->getName(), $right['task']->getName());
    }

    /**
     *
     * @param array $left
     * @param array $right
     * @return int
     */
    private function compareMaintenanceHistoryAscending(array $left, array $right): int
    {
        if ($left['odometer'] !== $right['odometer']) {
            return $left['odometer'] <=> $right['odometer'];
        }

        return $left['date']->getTimestamp() <=> $right['date']->getTimestamp();
    }

    /**
     *
     * @param array $left
     * @param array $right
     * @return int
     */
    private function compareMaintenanceHistoryDescending(array $left, array $right): int
    {
        if ($left['odometer'] !== $right['odometer']) {
            return $right['odometer'] <=> $left['odometer'];
        }

        return $right['date']->getTimestamp() <=> $left['date']->getTimestamp();
    }

    /**
     */
    private function sortMaintenances()
    {
        $iterator = $this->maintenances->getIterator();
        $iterator->uasort(function ($a, $b) {
            return ($a->getDate() < $b->getDate()) ? - 1 : 1;
        });
        $this->maintenances = new ArrayCollection(iterator_to_array($iterator));
    }
}
