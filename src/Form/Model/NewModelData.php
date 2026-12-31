<?php
namespace App\Form\Model;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * What the "new model" form collects.
 */
class NewModelData
{
    /** An existing manufacturer, or null when a new one is typed in. */
    public $manufacturer;

    #[Assert\Length(max: 255)]
    public $manufacturerName;

    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    public $name;

    #[Assert\Length(max: 255)]
    public $alterName;

    #[Assert\Range(min: 0, max: 20000)]
    public $displacement;

    #[Assert\Range(min: 1885, max: 2200)]
    public $yearFrom;

    #[Assert\Range(min: 1885, max: 2200)]
    public $yearTo;

    #[Assert\Range(min: 0, max: 999.99)]
    public $fuelTankSize;

    /** Where the plan starts from: "", "template:<key>" or "model:<id>". */
    public $planSource = '';

    #[Assert\Callback]
    public function validate(ExecutionContextInterface $context): void
    {
        if ($this->manufacturer === null && trim((string) $this->manufacturerName) === '') {
            $context->buildViolation('model.manufacturer_required')->atPath('manufacturerName')->addViolation();
        }

        if ($this->yearFrom !== null && $this->yearTo !== null && $this->yearTo < $this->yearFrom) {
            $context->buildViolation('model.years_reversed')->atPath('yearTo')->addViolation();
        }
    }
}
