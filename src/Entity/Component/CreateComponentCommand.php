<?php
namespace App\Entity\Component;

class CreateComponentCommand
{
    /** Stable identifier for entries of the standard catalogue; empty for the ones typed in by hand. */
    public $code;

    public $name;

    /** Names in other languages, by locale code. */
    public $translations = [];
}
