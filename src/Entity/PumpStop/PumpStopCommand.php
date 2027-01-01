<?php

namespace App\Entity\PumpStop;

use App\Refueling\Currencies;

/**
 * A stop at a pump, as it was typed in. Anything that is not known is null.
 */
final class PumpStopCommand
{
    public string $id;
    public \DateTime $happenedOn;
    public ?float $latitude = null;
    public ?float $longitude = null;
    public ?float $paid = null;
    public string $currency = Currencies::EURO;
    public ?float $euros = null;
    public string $comment = '';

    /** Whether its photos stay once the figures are there. */
    public bool $keepsPhotos = false;

    /** @var list<PumpTurnCommand> in the order they were filled */
    public array $turns = [];
}
