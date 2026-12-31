<?php
namespace App\Entity\Bike;

use Doctrine\ORM\Mapping as ORM;
use App\Entity\Base\AggregateBase;
use App\Entity\Component\Component;
use App\Entity\Maintenance\CreateMaintenanceCommand;
use App\Entity\Maintenance\Maintenance;
use App\Entity\Model\Model;
use App\Entity\Refueling\CreateRefuelingCommand;
use App\Entity\Refueling\Refueling;
use App\Entity\ServicePlan\PlanLine;
use App\Entity\ServicePlan\PlanLineCommand;
use App\Entity\Task\Task;
use App\Entity\User\User;
use App\Entity\Workshop\Workshop;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use DateInterval;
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

    private const SERVICE_WARNING_FRACTION = 0.1;

    private const SERVICE_WARNING_MAX_DISTANCE = 500;

    private const SERVICE_WARNING_MAX_DAYS = 14;

    private const SERVICE_WARNING_MAX_DAYS_YEARLY = 30;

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
        $this->vin = $c->vin ?? "";
        $this->purchaseOdometer = $c->purchaseOdometer;
        $this->fuelTankSize = $c->fuelTanksize;

        $this->maintenances = new ArrayCollection();
        $this->refuelings = new ArrayCollection();

        $this->pictureFilename = $c->pictureFilename ?? "";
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
        throw new \Exception("Not implemented yet.");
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
        if ($this->lastRefueling == null || $refueling->getDate() >= $this->lastRefueling->getDate()) {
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
     * @return Maintenance
     */
    public function createMaintenance(CreateMaintenanceCommand $c, User $user): Maintenance
    {
        if (! $c->date instanceof DateTimeInterface)
            throw new \Exception("Can't create a maintenance without a date.");

        $minimumOdometer = $this->getHighestOdometerUntil($c->date);
        if ((int) ($c->odometer ?? 0) < $minimumOdometer)
            throw new \Exception("Maintenance odometer state (" . (int) ($c->odometer ?? 0) . ") is smaller 
											than the odometer state already recorded by that date (" . $minimumOdometer . ").");

        $maintenance = new Maintenance($c, $this, $user);
        $this->maintenances->add($maintenance);
        $this->sortMaintenances();
        $this->lastMaintenance = $this->maintenances->last();
        return $maintenance;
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
     * @return int
     */
    public function getExcludedRefuelings(): int
    {
        return $this->calculateRefuelingStats()["excludedRefuelings"];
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
     * Where every followed task of the service plan stands today.
     *
     * @return array
     */
    public function getServiceStatuses(): array
    {
        $statuses = [];
        $referenceDate = new DateTimeImmutable('today');

        foreach ($this->getServicePlan() as $entry) {
            if (! $entry['line']->isTracked())
                continue;

            $statuses[] = $this->buildServiceStatus($entry['line'], $entry['source'], $referenceDate);
        }

        return $statuses;
    }

    /**
     *
     * @return array
     */
    public function getUpcomingServiceEvents(): array
    {
        $statuses = $this->getServiceStatuses();
        usort($statuses, [$this, 'compareServiceStatuses']);

        return array_slice($statuses, 0, self::UPCOMING_SERVICE_LIMIT);
    }

    /**
     *
     * @return array
     */
    public function getServiceAlerts(): array
    {
        $alerts = array_filter(
            $this->getServiceStatuses(),
            static fn (array $status): bool => $status['status'] !== 'ok'
        );

        usort($alerts, [$this, 'compareServiceStatuses']);

        return array_values($alerts);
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
     *
     * @return array
     */
    private function calculateRefuelingStats(): array
    {
        $n = 0;
        $nValid = 0;
        $nExcluded = 0;
        $consAccu = 0;
        $fuelAccu = 0;
        $priceAccu = 0;
        $minimumFuelQuantity = $this->getMinimumUsefulRefuelingQuantity();

        foreach ($this->refuelings as $r) {
            if ($r->isStatisticallyRelevant($minimumFuelQuantity)) {
                $nValid ++;
                $consAccu += $r->getConsumption() ?? 0;
            } elseif ($r->isValid()) {
                $nExcluded ++;
            }
            $n ++;
            $fuelAccu += $r->getFuelQuantity();
            $priceAccu += $r->getPrice();
        }
        $avgCons = $nValid > 0 ? ($consAccu / $nValid) : 0;
        $range = $avgCons > 0 ? (($this->getFuelTankSize() / $avgCons) * 100) : 0;
        return [
            "numberOfRefuelings" => $n,
            "totalFuelQuantity" => $fuelAccu,
            "totalFuelPrice" => $priceAccu,
            "averageConsumption" => $avgCons,
            "averageRange" => $range,
            "qualifiedRefuelings" => $nValid,
            "excludedRefuelings" => $nExcluded,
            "minimumFuelQuantity" => $minimumFuelQuantity,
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
     * Where one plan line stands: how far it is from being due by distance,
     * by time, or by both, and which of the two is closer.
     *
     * @param PlanLine $planLine
     * @param string $source 'model' or 'bike'
     * @param DateTimeImmutable $referenceDate
     * @return array
     */
    private function buildServiceStatus(PlanLine $planLine, string $source, DateTimeImmutable $referenceDate): array
    {
        $task = $planLine->getTask();
        $distance = $planLine->getDistance();
        $months = $planLine->getMonths();
        $lastServiceDate = $this->resolveLastTaskDate($task);
        $lastServiceOdometer = $this->getLastTaskOdometer($task);

        $status = [
            'task' => $task,
            'planLine' => $planLine,
            'source' => $source,
            'distance' => $distance,
            'months' => $months,
            'notes' => $planLine->getNotes(),
            'status' => 'ok',
            'dueBy' => null,
            'remainingDistance' => null,
            'remainingDays' => null,
            'warningDistance' => null,
            'warningDays' => null,
            'dueOdometer' => null,
            'dueDate' => null,
            'lastServiceDate' => $lastServiceDate,
            'lastServiceOdometer' => $lastServiceOdometer > 0 ? $lastServiceOdometer : null,
            'hasRecordedService' => $lastServiceDate !== null || $lastServiceOdometer > 0,
            'usesPurchaseBaseline' => false,
            'sortValue' => PHP_FLOAT_MAX,
        ];

        // How much of the interval is left, per unit; the smaller one is the
        // one that comes first.
        $remainingFractions = [];
        $statuses = [];

        if ($distance !== null) {
            $baselineOdometer = $lastServiceOdometer > 0 ? $lastServiceOdometer : $this->getPurchaseOdometer();
            $status['usesPurchaseBaseline'] = $status['usesPurchaseBaseline'] || $lastServiceOdometer === 0;
            $status['warningDistance'] = $this->resolveDistanceWarning($distance);
            $status['dueOdometer'] = $baselineOdometer + $distance;
            $status['remainingDistance'] = $status['dueOdometer'] - $this->getOdometer();

            $statuses['distance'] = $this->resolveServiceStatus($status['remainingDistance'], $status['warningDistance']);
            $remainingFractions['distance'] = $status['remainingDistance'] / $distance;
        }

        if ($months !== null) {
            $baselineDate = DateTimeImmutable::createFromInterface($lastServiceDate ?? $this->getPurchaseDate())->setTime(0, 0);
            $dueDate = $baselineDate->add(new DateInterval('P' . $months . 'M'));
            $intervalDays = max(1, (int) $baselineDate->diff($dueDate)->format('%a'));

            $status['usesPurchaseBaseline'] = $status['usesPurchaseBaseline'] || $lastServiceDate === null;
            $status['warningDays'] = $this->resolveTimeWarning($months, $intervalDays);
            $status['dueDate'] = $dueDate;
            $status['remainingDays'] = (int) $referenceDate->diff($dueDate)->format('%r%a');

            $statuses['time'] = $this->resolveServiceStatus($status['remainingDays'], $status['warningDays']);
            $remainingFractions['time'] = $status['remainingDays'] / $intervalDays;
        }

        // The unit to show first is the one in the worst state, and between
        // equals the one with the least of its interval left.
        $rank = ['overdue' => 0, 'warning' => 1, 'ok' => 2];
        $dueBy = null;
        foreach ($statuses as $unit => $unitStatus) {
            if ($dueBy === null
                || $rank[$unitStatus] < $rank[$statuses[$dueBy]]
                || ($rank[$unitStatus] === $rank[$statuses[$dueBy]] && $remainingFractions[$unit] < $remainingFractions[$dueBy])) {
                $dueBy = $unit;
            }
        }

        if ($dueBy !== null) {
            $status['dueBy'] = $dueBy;
            $status['status'] = $statuses[$dueBy];
            $status['sortValue'] = $remainingFractions[$dueBy];
        }

        return $status;
    }

    /**
     *
     * @param Task $task
     * @return DateTimeInterface|null
     */
    private function resolveLastTaskDate(Task $task): ?DateTimeInterface
    {
        $lastTaskTimestamp = $this->getLastTaskDate($task);

        if ($lastTaskTimestamp <= 0) {
            return null;
        }

        return (new DateTimeImmutable())->setTimestamp($lastTaskTimestamp);
    }

    /**
     * How many kilometres before the due point a task counts as "due soon".
     *
     * Short intervals get a proportional window: with a fixed 500 km window a
     * task that repeats every 300 km would never be "ok".
     *
     * @param int $distance
     * @return int
     */
    private function resolveDistanceWarning(int $distance): int
    {
        $proportional = max(1, (int) round($distance * self::SERVICE_WARNING_FRACTION));

        return min(self::SERVICE_WARNING_MAX_DISTANCE, $proportional);
    }

    /**
     * How many days before the due date a task counts as "due soon": a tenth
     * of the interval, but at most two weeks, or a month for yearly tasks.
     *
     * @param int $months
     * @param int $intervalDays
     * @return int
     */
    private function resolveTimeWarning(int $months, int $intervalDays): int
    {
        $proportional = max(1, (int) round($intervalDays * self::SERVICE_WARNING_FRACTION));
        $longest = $months >= 12 ? self::SERVICE_WARNING_MAX_DAYS_YEARLY : self::SERVICE_WARNING_MAX_DAYS;

        return min($longest, $proportional);
    }

    /**
     *
     * @param int $remaining
     * @param int $warningThreshold
     * @return string
     */
    private function resolveServiceStatus(int $remaining, int $warningThreshold): string
    {
        if ($remaining < 0) {
            return 'overdue';
        }

        if ($remaining <= $warningThreshold) {
            return 'warning';
        }

        return 'ok';
    }

    /**
     *
     * @param array $left
     * @param array $right
     * @return int
     */
    private function compareServiceStatuses(array $left, array $right): int
    {
        $priority = [
            'overdue' => 0,
            'warning' => 1,
            'ok' => 2,
        ];

        $leftPriority = $priority[$left['status']] ?? 99;
        $rightPriority = $priority[$right['status']] ?? 99;

        if ($leftPriority !== $rightPriority) {
            return $leftPriority <=> $rightPriority;
        }

        if ($left['sortValue'] !== $right['sortValue']) {
            return $left['sortValue'] <=> $right['sortValue'];
        }

        return strcmp($left['task']->getName(), $right['task']->getName());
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
                if ($task->getComponent() == null) {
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
                if ($task->getComponent() != $component) {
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
                'workshop' => $maintenance->getWorkshop()->getName(),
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
