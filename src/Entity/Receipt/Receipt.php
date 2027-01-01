<?php

namespace App\Entity\Receipt;

use App\Entity\Base\AggregateBase;
use App\Entity\Maintenance\Maintenance;
use App\Entity\User\User;
use Doctrine\ORM\Mapping as ORM;

/**
 * The receipt of a service: a photo or a PDF. The file itself is kept in a
 * folder that the web server does not serve (App\Receipt\ReceiptStore).
 *
 * @ORM\Entity
 * @ORM\Table(name="receipt")
 */
class Receipt extends AggregateBase
{
    /** What can be kept => the ending of the file it is kept in. */
    public const TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ];

    /**
     * @ORM\ManyToOne(targetEntity="App\Entity\Maintenance\Maintenance", inversedBy="receipts")
     * @ORM\JoinColumn(nullable=false)
     */
    private $maintenance;

    /**
     * What the file was called on the phone or computer it came from.
     *
     * @ORM\Column(type="string", length=255)
     */
    private $name;

    /**
     * @ORM\Column(type="string", length=32)
     */
    private $type;

    public function __construct(Maintenance $maintenance, string $name, string $type, User $user)
    {
        if (! isset(self::TYPES[$type])) {
            throw new \InvalidArgumentException('A receipt is a photo or a PDF, not '.$type.'.');
        }

        parent::__construct($user);
        $this->maintenance = $maintenance;
        $this->name = mb_substr(trim($name), 0, 255);
        $this->type = $type;
    }

    public function getMaintenance(): Maintenance
    {
        return $this->maintenance;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function isPicture(): bool
    {
        return str_starts_with($this->type, 'image/');
    }

    /**
     * The file it is kept in. Nothing that was sent with it is part of the name.
     */
    public function getFilename(): string
    {
        return $this->id->toString().'.'.self::TYPES[$this->type];
    }
}
