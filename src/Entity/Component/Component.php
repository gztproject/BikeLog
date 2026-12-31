<?php
namespace App\Entity\Component;

use App\Entity\Base\AggregateBase;
use App\Entity\Base\TranslatedNameTrait;
use App\Entity\User\User;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * Something on a vehicle that gets serviced: engine oil, chain, brake pads.
 *
 * There is one list for everybody. A vehicle does not "have" components; it
 * only has the ones that its service plan or its history mention, so a
 * shaft-driven bike never sees a chain.
 *
 * @ORM\Entity(repositoryClass="App\Repository\Component\ComponentRepository")
 */
class Component extends AggregateBase
{
    use TranslatedNameTrait;

    /**
     * Stable identifier of a standard catalogue entry, null for hand-made ones.
     *
     * @ORM\Column(type="string", length=64, unique=true, nullable=true)
     */
    private $code;

    /**
     *
     * @ORM\OneToMany(targetEntity="App\Entity\Task\Task", mappedBy="component")
     */
    private $tasks;

    /**
     *
     * @param CreateComponentCommand $c
     * @param User $user
     */
    public function __construct(CreateComponentCommand $c, User $user)
    {
        parent::__construct($user);
        $this->code = trim((string) $c->code) === '' ? null : trim($c->code);
        $this->setNames((string) $c->name, $c->translations);
        $this->tasks = new ArrayCollection();
    }

    /**
     *
     * @param UpdateComponentCommand $c
     * @param User $user
     * @return Component
     */
    public function update(UpdateComponentCommand $c, User $user): Component
    {
        $this->setNames((string) $c->name, $c->translations);
        parent::updateBase($user);

        return $this;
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
     * @return Collection
     */
    public function getTasks(): Collection
    {
        return $this->tasks;
    }

    public function __toString(): string
    {
        return $this->getName();
    }
}
