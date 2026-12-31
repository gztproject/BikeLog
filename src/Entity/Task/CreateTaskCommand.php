<?php
namespace App\Entity\Task;

class CreateTaskCommand
{
    /** Stable identifier for entries of the standard catalogue; empty for the ones typed in by hand. */
    public $code;

    /** The component the work is done on; empty for general work. */
    public $component;

    public $name;

    /** Names in other languages, by locale code. */
    public $translations = [];

    public $description;

    public $comment;
}
