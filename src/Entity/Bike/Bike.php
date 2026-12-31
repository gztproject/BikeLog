<?php
namespace App\Entity\Bike;

use Doctrine\ORM\Mapping as ORM;
use App\Entity\Base\AggregateBase;
use App\Entity\Maintenance\CreateMaintenanceCommand;
use App\Entity\Maintenance\Maintenance;
use App\Entity\Model\Model;
use App\Entity\Task\Task;
use App\Entity\User\User;
use App\Entity\Workshop\Workshop;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\Common\Collections\Criteria;
use Doctrine\Common\Collections\Expr\Comparison;
use App\Entity\Part\CreatePartCommand;
use App\Entity\Part\Part;
use App\Entity\Part\iHasParts;
use App\Entity\Refueling\CreateRefuelingCommand;
use App\Entity\Refueling\Refueling;
use App\Entity\ServiceInterval\CreateServiceIntervalCommand;
use App\Entity\ServiceInterval\ServiceInterval;
use App\Entity\ServiceInterval\iHasServiceIntervals;
use DateInterval;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use App\Entity\Task\CreateTaskCommand;

/**
 *
 * @ORM\Entity(repositoryClass="App\Repository\Bike\BikeRepository")
 */
class Bike extends AggregateBase implements iHasServiceIntervals
{
    private const MINIMUM_REFUELING_SAMPLE_LITERS = 3.0;

    private const MINIMUM_REFUELING_SAMPLE_RATIO = 0.18;

    private const UPCOMING_SERVICE_LIMIT = 5;

    private const PERFORMANCE_UNDER_THRESHOLD = 0.85;

    private const PERFORMANCE_OVER_THRESHOLD = 1.15;

    private const SERVICE_WARNING_FRACTION = 0.1;

    private const SERVICE_WARNING_MAX_DISTANCE = 500;

    private const SERVICE_WARNING_MAX_DAYS = 7;

    /**
     *
     * @ORM\ManyToOne(targetEntity="App\Entity\User\User", inversedBy="bikes")
     */
    private $owner;

    /**
     *
     * @ORM\ManyToOne(targetEntity="App\Entity\Model\Model")
     */
    private $model;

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
     *
     * @ORM\OneToMany(targetEntity="App\Entity\ServiceInterval\ServiceInterval", mappedBy="bike")
     */
    private $customServiceIntervals;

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
        $this->nickname = $c->nickname ?? "";
        $this->model = $c->model;
        $this->owner = $user;
        $this->purchasePrice = $c->purchasePrice;
        $this->purchaseDate = $c->purchaseDate;
        $this->year = $c->year;
        $this->customServiceIntervals = new ArrayCollection();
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
     * Creates a CUSTOM(!) ServiceInterval or overrides it.
     *
     * @param CreateServiceIntervalCommand $c
     * @param User $user
     * @return ServiceInterval
     */
    public function createServiceInterval(CreateServiceIntervalCommand $c, User $user): ServiceInterval
    {
        $csi = new ServiceInterval($c, $this, $user);
        $this->customServiceIntervals->add($csi);
        return $csi;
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

    
    public function CreateCustomServiceInterval(CreateServiceIntervalCommand $c, User $user): Part
    { 
        $csi = new ServiceInterval($c, $this, $user);
        $this->customServiceIntervals->add($csi);
        return $csi;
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
        if (trim($this->getNickname()) == "")
            return $this->getModel()->getName() . " " . $this->getModel()->getAlterName();

        return $this->getNickname();
    }

    /**
     *
     * @return Model
     */
    public function getModel(): Model
    {
        return $this->model;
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
     *
     * @return Collection
     */
    public function getCustomServiceIntervals(): Collection
    {
        return $this->customServiceIntervals;
    }

    /**
     *
     * @return Collection
     */
    public function getServiceIntervals(): Collection
    {
        $intervals = new ArrayCollection();

        // If we have no overrides
        if ($this->customServiceIntervals->count() == 0)
            return $this->getModel()->getServiceIntervals();

        // Find defaults and overriden defaults
        foreach ($this->getModel()->getServiceIntervals() as $i) {
            $intervals->add($this->customServiceIntervals->matching(new Criteria(new Comparison('task', "=", $i->getTask())))[0] ?? $i);

            // $intervals->add ( $this->customServiceIntervals->filter ( function ($custom) use ($i) {
            // return $custom->getTask () == $i->getTask () ? $custom : $i;
            // } ) [0] );
        }

        // Add custom intervals
        foreach ($this->customServiceIntervals as $i) {
            if ($intervals->matching(new Criteria(new Comparison('task', "=", $i->getTask())))
                ->isEmpty())
                $intervals->add($i);
        }
        return $intervals;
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
            return $this->getModel()->getPictureFilename();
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
        return $this->getModel()->getFuelTankSize();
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
     *
     * @return array
     */
    public function getServiceIntervalStatuses(): array
    {
        $statuses = [];
        $referenceDate = new DateTimeImmutable('today');

        foreach ($this->getServiceIntervals() as $interval) {
            $statuses[] = $this->buildServiceIntervalStatus($interval, $referenceDate);
        }

        return $statuses;
    }

    /**
     *
     * @return array
     */
    public function getUpcomingServiceEvents(): array
    {
        $statuses = $this->getServiceIntervalStatuses();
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
            $this->getServiceIntervalStatuses(),
            static fn (array $status): bool => $status['status'] !== 'ok'
        );

        usort($alerts, [$this, 'compareServiceStatuses']);

        return array_values($alerts);
    }

    /**
     *
     * @return array
     */
    public function getPartStatistics(): array
    {
        $serviceIntervalsByTaskId = [];
        foreach ($this->getServiceIntervals() as $serviceInterval) {
            $serviceIntervalsByTaskId[$serviceInterval->getTask()->getId()->toString()] = $serviceInterval;
        }

        $serviceStatusesByTaskId = [];
        foreach ($this->getServiceIntervalStatuses() as $status) {
            $serviceStatusesByTaskId[$status['task']->getId()->toString()] = $status;
        }

        $parts = [];
        foreach ($this->getRelevantPartTasks() as $task) {
            $part = $task->getPart();

            if ($part == null) {
                continue;
            }

            $partId = $part->getId()->toString();
            if (! array_key_exists($partId, $parts)) {
                $parts[$partId] = [
                    'part' => $part,
                    'name' => $part->getName(),
                    'taskStats' => [],
                ];
            }

            $taskId = $task->getId()->toString();
            $parts[$partId]['taskStats'][] = $this->buildPartTaskStatistic(
                $task,
                $serviceIntervalsByTaskId[$taskId] ?? null,
                $serviceStatusesByTaskId[$taskId] ?? null
            );
        }

        foreach ($parts as $partId => $partStatistics) {
            $history = $this->getPartMaintenanceHistory($partStatistics['part']);
            $historyForAverage = $history;
            usort($historyForAverage, [$this, 'compareMaintenanceHistoryAscending']);

            $trackedTaskCount = 0;
            $alertCount = 0;
            $underperformerCount = 0;
            $overperformerCount = 0;
            $onTargetCount = 0;

            foreach ($partStatistics['taskStats'] as $taskStat) {
                if ($taskStat['serviceInterval'] != null) {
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

            usort($partStatistics['taskStats'], [$this, 'comparePartTaskStatistics']);

            $lastService = $history[0] ?? null;
            $parts[$partId] = array_merge($partStatistics, [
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
                'status' => $this->resolvePartStatus($alertCount, $underperformerCount, $trackedTaskCount),
            ]);
        }

        $partStatistics = array_values($parts);
        usort($partStatistics, [$this, 'comparePartStatistics']);

        return $partStatistics;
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
     *
     * @param ServiceInterval $serviceInterval
     * @param DateTimeImmutable $referenceDate
     * @return array
     */
    private function buildServiceIntervalStatus(ServiceInterval $serviceInterval, DateTimeImmutable $referenceDate): array
    {
        $task = $serviceInterval->getTask();
        $intervalType = $serviceInterval->getIntervalType();
        $lastServiceDate = $this->resolveLastTaskDate($task);
        $lastServiceOdometer = $this->getLastTaskOdometer($task);

        if (in_array($intervalType, [ServiceInterval::ABSOLUTE_DISTANCE, ServiceInterval::RELATIVE_DISTANCE], true)) {
            $baselineOdometer = $lastServiceOdometer > 0 ? $lastServiceOdometer : $this->getPurchaseOdometer();
            $warningDistance = $this->resolveServiceWarningThreshold($intervalType, $serviceInterval->getInterval());
            $dueOdometer = $baselineOdometer + $serviceInterval->getInterval();
            $remainingDistance = $dueOdometer - $this->getOdometer();

            return [
                'task' => $task,
                'interval' => $serviceInterval->getInterval(),
                'intervalType' => $intervalType,
                'status' => $this->resolveServiceStatus($remainingDistance, $warningDistance),
                'remainingDistance' => $remainingDistance,
                'remainingDays' => null,
                'warningDistance' => $warningDistance,
                'warningDays' => null,
                'dueOdometer' => $dueOdometer,
                'dueDate' => null,
                'lastServiceDate' => $lastServiceDate,
                'lastServiceOdometer' => $lastServiceOdometer > 0 ? $lastServiceOdometer : null,
                'hasRecordedService' => $lastServiceOdometer > 0,
                'usesPurchaseBaseline' => $lastServiceOdometer === 0,
                'sortValue' => $remainingDistance,
            ];
        }

        $baselineDate = $lastServiceDate ?? DateTimeImmutable::createFromInterface($this->getPurchaseDate())->setTime(0, 0);
        $warningDays = $this->resolveServiceWarningThreshold($intervalType, $serviceInterval->getInterval());
        $dueDate = $this->calculateServiceDueDate($baselineDate, $intervalType, $serviceInterval->getInterval());
        $remainingDays = (int) $referenceDate->diff($dueDate)->format('%r%a');

        return [
            'task' => $task,
            'interval' => $serviceInterval->getInterval(),
            'intervalType' => $intervalType,
            'status' => $this->resolveServiceStatus($remainingDays, $warningDays),
            'remainingDistance' => null,
            'remainingDays' => $remainingDays,
            'warningDistance' => null,
            'warningDays' => $warningDays,
            'dueOdometer' => null,
            'dueDate' => $dueDate,
            'lastServiceDate' => $lastServiceDate,
            'lastServiceOdometer' => $lastServiceOdometer > 0 ? $lastServiceOdometer : null,
            'hasRecordedService' => $lastServiceDate !== null,
            'usesPurchaseBaseline' => $lastServiceDate === null,
            'sortValue' => $remainingDays,
        ];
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
     *
     * @param DateTimeImmutable $baselineDate
     * @param int $intervalType
     * @param int $interval
     * @return DateTimeImmutable
     */
    private function calculateServiceDueDate(DateTimeImmutable $baselineDate, int $intervalType, int $interval): DateTimeImmutable
    {
        return match ($intervalType) {
            ServiceInterval::DAYS => $baselineDate->add(new DateInterval('P' . $interval . 'D')),
            ServiceInterval::MONTHS => $baselineDate->add(new DateInterval('P' . $interval . 'M')),
            ServiceInterval::YEARS => $baselineDate->add(new DateInterval('P' . $interval . 'Y')),
            default => $baselineDate,
        };
    }

    /**
     * How long before the due point a task counts as "due soon", in km for
     * distance intervals and in days for the others.
     *
     * Short intervals get a proportional window: with a fixed 500 km window a
     * task that repeats every 300 km would never be "ok".
     *
     * @param int $intervalType
     * @param int $interval
     * @return int
     */
    private function resolveServiceWarningThreshold(int $intervalType, int $interval): int
    {
        $proportional = max(1, (int) round($interval * self::SERVICE_WARNING_FRACTION));

        return match ($intervalType) {
            ServiceInterval::ABSOLUTE_DISTANCE, ServiceInterval::RELATIVE_DISTANCE => min(self::SERVICE_WARNING_MAX_DISTANCE, $proportional),
            ServiceInterval::DAYS => min(self::SERVICE_WARNING_MAX_DAYS, $proportional),
            ServiceInterval::MONTHS => 14,
            ServiceInterval::YEARS => 30,
            default => 0,
        };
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
     *
     * @return array
     */
    private function getRelevantPartTasks(): array
    {
        $tasks = [];

        foreach ($this->getServiceIntervals() as $serviceInterval) {
            $task = $serviceInterval->getTask();
            if ($task->getPart() == null) {
                continue;
            }

            $tasks[$task->getId()->toString()] = $task;
        }

        foreach ($this->maintenances as $maintenance) {
            foreach ($maintenance->getMaintenanceTasks() as $maintenanceTask) {
                $task = $maintenanceTask->getTask();
                if ($task->getPart() == null) {
                    continue;
                }

                $tasks[$task->getId()->toString()] = $task;
            }
        }

        $taskList = array_values($tasks);
        usort($taskList, static function (Task $left, Task $right): int {
            $leftPart = $left->getPart()?->getName() ?? '';
            $rightPart = $right->getPart()?->getName() ?? '';

            if ($leftPart !== $rightPart) {
                return strcmp($leftPart, $rightPart);
            }

            return strcmp($left->getName(), $right->getName());
        });

        return $taskList;
    }

    /**
     *
     * @param Task $task
     * @param ServiceInterval|null $serviceInterval
     * @param array|null $serviceStatus
     * @return array
     */
    private function buildPartTaskStatistic(Task $task, ?ServiceInterval $serviceInterval, ?array $serviceStatus): array
    {
        $history = $this->getTaskMaintenanceHistory($task);
        $averageDistance = $this->calculateAverageDistanceBetweenEvents($history);
        $averageDays = $this->calculateAverageDaysBetweenEvents($history);
        $performance = $this->resolveTaskPerformance($serviceInterval, $averageDistance, $averageDays);
        $lastService = empty($history) ? null : $history[count($history) - 1];

        return [
            'task' => $task,
            'serviceInterval' => $serviceInterval,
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
     * @param Part $part
     * @return array
     */
    private function getPartMaintenanceHistory(Part $part): array
    {
        $history = [];

        foreach ($this->maintenances as $maintenance) {
            $taskNames = [];
            $taskCost = 0.0;

            foreach ($maintenance->getMaintenanceTasks() as $maintenanceTask) {
                $task = $maintenanceTask->getTask();
                if ($task->getPart() != $part) {
                    continue;
                }

                $taskNames[$task->getId()->toString()] = $task->getName();
                $taskCost += $maintenanceTask->getCost();
            }

            if (empty($taskNames)) {
                continue;
            }

            $history[] = [
                'maintenance' => $maintenance,
                'date' => DateTimeImmutable::createFromInterface($maintenance->getDate()),
                'dateString' => $maintenance->getDateString(),
                'odometer' => $maintenance->getOdometer(),
                'tasks' => array_values($taskNames),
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
     *
     * @param ServiceInterval|null $serviceInterval
     * @param float|null $averageDistance
     * @param int|null $averageDays
     * @return array
     */
    private function resolveTaskPerformance(?ServiceInterval $serviceInterval, ?float $averageDistance, ?int $averageDays): array
    {
        if ($serviceInterval == null) {
            return [
                'key' => 'not_tracked',
                'tone' => 'info',
                'ratio' => null,
                'actualValue' => null,
                'actualUnit' => null,
            ];
        }

        $intervalType = $serviceInterval->getIntervalType();
        $expectedValue = $this->isDistanceIntervalType($intervalType)
            ? $serviceInterval->getInterval()
            : $this->normalizeIntervalToDays($intervalType, $serviceInterval->getInterval());
        $actualValue = $this->isDistanceIntervalType($intervalType) ? $averageDistance : $averageDays;
        $actualUnit = $this->isDistanceIntervalType($intervalType) ? 'km' : 'days';

        if ($actualValue == null || $expectedValue <= 0) {
            return [
                'key' => 'not_enough_history',
                'tone' => 'info',
                'ratio' => null,
                'actualValue' => $actualValue,
                'actualUnit' => $actualUnit,
            ];
        }

        $ratio = $actualValue / $expectedValue;
        if ($ratio < self::PERFORMANCE_UNDER_THRESHOLD) {
            return [
                'key' => 'underperforming',
                'tone' => 'warning',
                'ratio' => $ratio,
                'actualValue' => $actualValue,
                'actualUnit' => $actualUnit,
            ];
        }

        if ($ratio > self::PERFORMANCE_OVER_THRESHOLD) {
            return [
                'key' => 'overperforming',
                'tone' => 'ok',
                'ratio' => $ratio,
                'actualValue' => $actualValue,
                'actualUnit' => $actualUnit,
            ];
        }

        return [
            'key' => 'on_target',
            'tone' => 'info',
            'ratio' => $ratio,
            'actualValue' => $actualValue,
            'actualUnit' => $actualUnit,
        ];
    }

    /**
     *
     * @param int $intervalType
     * @return bool
     */
    private function isDistanceIntervalType(int $intervalType): bool
    {
        return in_array($intervalType, [ServiceInterval::ABSOLUTE_DISTANCE, ServiceInterval::RELATIVE_DISTANCE], true);
    }

    /**
     *
     * @param int $intervalType
     * @param int $interval
     * @return int
     */
    private function normalizeIntervalToDays(int $intervalType, int $interval): int
    {
        return match ($intervalType) {
            ServiceInterval::DAYS => $interval,
            ServiceInterval::MONTHS => $interval * 30,
            ServiceInterval::YEARS => $interval * 365,
            default => $interval,
        };
    }

    /**
     *
     * @param int $alertCount
     * @param int $underperformerCount
     * @param int $trackedTaskCount
     * @return string
     */
    private function resolvePartStatus(int $alertCount, int $underperformerCount, int $trackedTaskCount): string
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
    private function comparePartStatistics(array $left, array $right): int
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
    private function comparePartTaskStatistics(array $left, array $right): int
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

    // /**
    // * Returns all of this bike's custom parts.
    // *
    // * @return Collection
    // */
    // public function getCustomParts(): Collection {
    // return $this->parts;
    // }

    // /**
    // * Returns all the generic parts from the model AND all the custom ones.
    // *
    // * {@inheritdoc}
    // * @see \App\Entity\Part\iHasParts::getParts()
    // */
    // public function getParts(): Collection {
    // $parts = new ArrayCollection ();
    // foreach ( $this->getModel ()->getParts () as $p )
    // $parts->add ( $p );
    // foreach ( $this->getCustomParts () as $p )
    // $parts->add ( $p );
    // return $parts;
    // }
}
