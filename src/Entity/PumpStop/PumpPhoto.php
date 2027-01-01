<?php

namespace App\Entity\PumpStop;

use App\Entity\Base\AggregateBase;
use App\Entity\User\User;
use Doctrine\ORM\Mapping as ORM;
use Ramsey\Uuid\Uuid;

/**
 * A photo that was taken at the pump, of an odometer or of what the pump
 * showed, to enter the figures from later. The file is kept in a folder that
 * the web server does not serve (App\PumpStop\PumpPhotoStore).
 *
 * Its id comes from the phone, like that of the stop.
 *
 * @ORM\Entity
 * @ORM\Table(name="pump_photo")
 */
class PumpPhoto extends AggregateBase
{
    /** What can be kept => the ending of the file it is kept in. */
    public const TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    /**
     * @ORM\ManyToOne(targetEntity="App\Entity\PumpStop\PumpStop", inversedBy="photos")
     * @ORM\JoinColumn(nullable=false, onDelete="CASCADE")
     */
    private $stop;

    /**
     * In the order they were taken.
     *
     * @ORM\Column(type="smallint")
     */
    private $position;

    /**
     * @ORM\Column(type="string", length=32)
     */
    private $type;

    public function __construct(string $id, PumpStop $stop, int $position, string $type, User $user)
    {
        if (! isset(self::TYPES[$type])) {
            throw new \InvalidArgumentException('A photo is a picture, not '.$type.'.');
        }

        parent::__construct($user);
        $this->id = Uuid::fromString($id);
        $this->stop = $stop;
        $this->position = $position;
        $this->type = $type;
    }

    public function getStop(): PumpStop
    {
        return $this->stop;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getFilename(): string
    {
        return $this->id->toString().'.'.self::TYPES[$this->type];
    }
}
