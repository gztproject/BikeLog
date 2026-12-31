<?php
namespace App\Entity\Component;

class UpdateComponentCommand
{
    public $name;

    /** Names in other languages, by locale code. */
    public $translations = [];

    public static function fromComponent(Component $component): self
    {
        $command = new self();
        $command->name = $component->getName();
        $command->translations = $component->getTranslations();

        return $command;
    }
}
