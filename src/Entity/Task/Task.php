<?php
namespace App\Entity\Task;

use App\Entity\Base\AggregateBaseWithComment;
use App\Entity\Base\TranslatedNameTrait;
use App\Entity\Component\Component;
use App\Entity\User\User;
use Doctrine\ORM\Mapping as ORM;

/**
 * A piece of work that can be done on a vehicle: "Replace engine oil".
 *
 * A task exists once and is shared by every service plan and every
 * maintenance entry, so "the last oil change" means the same thing whichever
 * model the plan came from.
 *
 * @ORM\Entity(repositoryClass="App\Repository\Task\TaskRepository")
 */
class Task extends AggregateBaseWithComment
{
    use TranslatedNameTrait;

    /**
     * The component the work is done on, null for general work.
     *
     * @ORM\ManyToOne(targetEntity="App\Entity\Component\Component", inversedBy="tasks")
     * @ORM\JoinColumn(name="component_id", referencedColumnName="id", nullable=true)
     */
    private $component;

    /**
     * Stable identifier of a standard catalogue entry, null for hand-made ones.
     *
     * @ORM\Column(type="string", length=64, unique=true, nullable=true)
     */
    private $code;

    /**
     *
     * @ORM\Column(type="string", length=1024, nullable=true)
     */
    private $description;

    /**
     *
     * @param CreateTaskCommand $c
     * @param User $user
     */
    public function __construct(CreateTaskCommand $c, User $user)
    {
        parent::__construct($user);
        $this->code = trim((string) $c->code) === '' ? null : trim($c->code);
        $this->component = $c->component;
        $this->setNames((string) $c->name, $c->translations);
        $this->setDescription($c->description);
        $this->comment = $c->comment ?? '';
    }

    /**
     *
     * @param UpdateTaskCommand $c
     * @param User $user
     * @return Task
     */
    public function update(UpdateTaskCommand $c, User $user): Task
    {
        $this->component = $c->component;
        $this->setNames((string) $c->name, $c->translations);
        $this->setDescription($c->description);
        parent::updateBase($user);

        return $this;
    }

    /**
     *
     * @return Component|NULL
     */
    public function getComponent(): ?Component
    {
        return $this->component;
    }

    /**
     *
     * @return string|NULL
     */
    /**
     * An entry that was typed in by hand and turns out to be a standard one
     * takes the standard code, so that it is still recognised after someone
     * renames it. A code, once there, never changes.
     *
     * @param string $code
     */
    public function adoptCode(string $code): void
    {
        if ($this->code === null && trim($code) !== '')
            $this->code = trim($code);
    }

    public function getCode(): ?string
    {
        return $this->code;
    }

    /**
     *
     * @return string
     */
    public function getDescription(): string
    {
        return $this->description ?? '';
    }

    public function __toString(): string
    {
        return $this->getName();
    }

    private function setDescription(?string $description): void
    {
        $description = trim((string) $description);
        // A description that only repeats the name says nothing.
        $this->description = ($description === '' || $description === $this->getName()) ? null : $description;
    }
}
