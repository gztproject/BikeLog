<?php
namespace App\Entity\Task;

class UpdateTaskCommand
{
    /** The component the work is done on; empty for general work. */
    public $component;

    public $name;

    /** Names in other languages, by locale code. */
    public $translations = [];

    public $description;

    public static function fromTask(Task $task): self
    {
        $command = new self();
        $command->component = $task->getComponent();
        $command->name = $task->getName();
        $command->translations = $task->getTranslations();
        $command->description = $task->getDescription();

        return $command;
    }
}
