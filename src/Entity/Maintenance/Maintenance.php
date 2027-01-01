<?php
namespace App\Entity\Maintenance;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use App\Entity\Base\AggregateBaseWithComment;
use App\Entity\MaintenanceTask\CreateMaintenanceTaskCommand;
use App\Entity\Task\Task;
use App\Entity\User\User;
use App\Entity\Workshop\Workshop;
use App\Entity\Bike\Bike;
use App\Entity\MaintenanceTask\MaintenanceTask;
use App\Entity\Receipt\Receipt;

/**
 *
 * @ORM\Entity(repositoryClass="App\Repository\Maintenance\MaintenanceRepository")
 */
class Maintenance extends AggregateBaseWithComment
{

    /**
     * Where it was done. None: at home.
     *
     * @ORM\ManyToOne(targetEntity="App\Entity\Workshop\Workshop", inversedBy="maintenances")
     */
    private $workshop;

    /**
     *
     * @ORM\ManyToOne(targetEntity="App\Entity\Bike\Bike", inversedBy="maintenances")
     */
    private $bike;

    /**
     *
     * @ORM\OneToMany(targetEntity="App\Entity\MaintenanceTask\MaintenanceTask", mappedBy="maintenance", cascade={"persist", "remove"}, orphanRemoval=true)
     */
    private $maintenanceTasks;

    /**
     *
     * @ORM\Column(type="date")
     */
    private $date;

    /**
     *
     * @ORM\Column(type="integer")
     */
    private $odometer;

    /**
     *
     * @ORM\Column(type="decimal", precision=5, scale=2)
     */
    private $spentTime;

    /**
     *
     * @ORM\Column(type="decimal", precision=10, scale=2)
     */
    private $unspecifiedCosts;

    /**
     * The receipts that were kept with it, in the order they were added.
     *
     * @ORM\OneToMany(targetEntity="App\Entity\Receipt\Receipt", mappedBy="maintenance", cascade={"persist", "remove"}, orphanRemoval=true)
     * @ORM\OrderBy({"createdOn" = "ASC", "id" = "ASC"})
     */
    private $receipts;

    /**
     * The workshop that wrote this into the book of someone else's vehicle. None when the owner did.
     *
     * @ORM\ManyToOne(targetEntity="App\Entity\Workshop\Workshop")
     * @ORM\JoinColumn(nullable=true)
     */
    private $recordedBy;

    /**
     *
     * @param CreateMaintenanceCommand $c
     * @param User $user
     * @param Workshop|null $recordedBy the workshop, when it records this for the owner of the vehicle
     * @throws \Exception
     */
    public function __construct(CreateMaintenanceCommand $c, Bike $bike, User $user, ?Workshop $recordedBy = null)
    {
        if ($user == null)
            throw new \Exception("Can't create entity without a user.");
        if ($c == null)
            throw new \Exception("Can't create entity without a command.");

        $spentTime = $c->spentTime ?? 0;
        $unspecifiedCosts = $c->unspecifiedCosts ?? 0;
        if (! is_numeric($spentTime) || ! ($spentTime >= 0))
            throw new \InvalidArgumentException("Spent time can't be negative.");
        if (! is_numeric($unspecifiedCosts) || ! ($unspecifiedCosts >= 0))
            throw new \InvalidArgumentException("Unspecified costs can't be negative.");

        parent::__construct($user);
        $this->workshop = $recordedBy ?? $c->workshop;
        $this->recordedBy = $recordedBy;
        $this->bike = $bike;
        $this->date = $c->date;
        $this->odometer = $c->odometer ?? 0;
        $this->spentTime = $spentTime;
        $this->unspecifiedCosts = $unspecifiedCosts;
        $this->comment = trim((string) $c->comment);
        $this->maintenanceTasks = new ArrayCollection();
        $this->receipts = new ArrayCollection();
    }

    /**
     *
     * @param UpdateMaintenanceCommand $c
     * @param User $user
     * @throws \Exception
     * @return Maintenance
     */
    public function update(UpdateMaintenanceCommand $c, User $user): Maintenance
    {
        if (! $c->date instanceof \DateTimeInterface)
            throw new \InvalidArgumentException("A maintenance needs a date.");
        if (! is_numeric($c->odometer) || $c->odometer < 0)
            throw new \InvalidArgumentException("The odometer can't be negative.");

        $spentTime = $c->spentTime ?? 0;
        $unspecifiedCosts = $c->unspecifiedCosts ?? 0;
        if (! is_numeric($spentTime) || ! ($spentTime >= 0))
            throw new \InvalidArgumentException("Spent time can't be negative.");
        if (! is_numeric($unspecifiedCosts) || ! ($unspecifiedCosts >= 0))
            throw new \InvalidArgumentException("Unspecified costs can't be negative.");

        // What a workshop recorded was done there, whoever corrects it.
        $this->workshop = $this->recordedBy ?? $c->workshop;
        $this->date = \DateTime::createFromInterface($c->date)->setTime(0, 0);
        $this->odometer = (int) $c->odometer;
        $this->spentTime = $spentTime;
        $this->unspecifiedCosts = $unspecifiedCosts;
        $this->comment = trim((string) $c->comment);

        // The tasks keep the place they had when the form was shown: one that
        // is still there is corrected, one that is gone is removed, the rest is new.
        $commands = $c->maintenanceTaskCommands ?? [];
        $recorded = $this->getTasksInOrder();
        foreach ($recorded as $place => $maintenanceTask) {
            if (isset($commands[$place]))
                $maintenanceTask->update($commands[$place], $user);
            else
                $this->maintenanceTasks->removeElement($maintenanceTask);
        }
        foreach ($commands as $place => $command) {
            if (! isset($recorded[$place]))
                $this->createMaintenanceTask($command, $user);
        }

        parent::updateBase($user);
        $this->bike->maintenancesChanged();
        return $this;
    }

    /**
     * The tasks in the order they were recorded, the same every time.
     *
     * @return MaintenanceTask[]
     */
    public function getTasksInOrder(): array
    {
        $tasks = $this->maintenanceTasks->toArray();
        usort($tasks, static function (MaintenanceTask $a, MaintenanceTask $b): int {
            return [$a->getCreatedOn()->getTimestamp(), (string) $a->getId()] <=> [$b->getCreatedOn()->getTimestamp(), (string) $b->getId()];
        });

        return $tasks;
    }

    /**
     *
     * @param CreateMaintenanceTaskCommand $c
     * @param User $user
     * @return MaintenanceTask
     */
    public function createMaintenanceTask(CreateMaintenanceTaskCommand $c, User $user): MaintenanceTask
    {
        $maintenanceTask = new MaintenanceTask($c, $this, $user);
        $this->maintenanceTasks->add($maintenanceTask);
        return $maintenanceTask;
    }

    public function getRecordedBy(): ?Workshop
    {
        return $this->recordedBy;
    }

    /**
     * Whether the last word on what a workshop recorded is that of the owner. The book says so.
     */
    public function isChangedByOwner(): bool
    {
        return $this->recordedBy !== null
            && $this->updatedBy !== null
            && $this->updatedBy->getId()->equals($this->bike->getOwner()->getId());
    }

    /**
     *
     * @return Workshop|null null when it was done at home
     */
    public function getWorkshop(): ?Workshop
    {
        return $this->workshop;
    }

    /**
     *
     * @return Bike
     */
    public function getBike(): Bike
    {
        return $this->bike;
    }

    /**
     *
     * @return Collection
     */
    public function getMaintenanceTasks(): Collection
    {
        return $this->maintenanceTasks;
    }

    /**
     *
     * @return \DateTimeInterface
     */
    public function getDate(): \DateTimeInterface
    {
        return $this->date;
    }

    /**
     *
     * @return string
     */
    public function getDateString(): string
    {
        return $this->date->format('j. n. Y');
    }

    /**
     * The year it was done in, to group a list by.
     *
     * @return int
     */
    public function getYear(): int
    {
        return (int) $this->date->format('Y');
    }

    /**
     *
     * @return int
     */
    public function getDateInt(): int
    {
        return $this->date->format('U');
    }

    /**
     *
     * @return string
     */
    public function getDescription($maxLen = 0, ?string $locale = null): string
    {
        $dscs = [];
        $description = "";
        $tasks = $this->getMaintenanceTasks();

        foreach ($tasks as $mt) {
            array_push($dscs, $mt->getDescription($locale));
        }

        if ($maxLen > 7) {
            if (count($dscs) < 2) {
                $description = $dscs[0];
                if (strlen($description) > $maxLen) {
                    $description = "+ 1";
                }
            } else {
                while (strlen(implode(", ", $dscs)) > $maxLen) {
                    array_pop($dscs);
                }                
                $description = implode(", ", $dscs);
                $description .= " + ". count($tasks) - 1;
            }
        } else
            $description = implode(", ", $dscs);

        return $description;
    }

    /**
     *
     * @return int
     */
    public function getOdometer(): int
    {
        return $this->odometer;
    }

    /**
     *
     * @return float
     */
    public function getSpentTime(): float
    {
        return $this->spentTime;
    }

    /**
     *
     * @return float
     */
    public function getUnspecifiedCosts(): float
    {
        return $this->unspecifiedCosts;
    }

    public function getTotalCost(): float
    {
        $c = $this->unspecifiedCosts;
        foreach ($this->maintenanceTasks as $mt) {
            $c += $mt->getCost();
        }
        return $c;
    }

    /**
     * @return Collection<int, Receipt>
     */
    public function getReceipts(): Collection
    {
        return $this->receipts;
    }

    public function addReceipt(Receipt $receipt): void
    {
        $this->receipts->add($receipt);
    }

    /**
     * Takes a receipt off this service. The caller deletes its file.
     */
    public function removeReceipt(Receipt $receipt): void
    {
        $this->receipts->removeElement($receipt);
    }

    /**
     *
     * @param Task $task
     * @return bool
     */
    public function hasTask(Task $task): bool
    {
        foreach ($this->getMaintenanceTasks() as $t) {
            if ($t->getTask() == $task)
                return true;
        }
        return false;
    }
}
