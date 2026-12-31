<?php

namespace App\Log;

use App\Due\DueItem;
use App\Due\DueList;
use App\Entity\Bike\Bike;
use App\Entity\Task\Task;
use Symfony\Component\Form\FormView;

/**
 * The tasks on the form of a service, to tick what was done: what is on it
 * already first, then the plan of the vehicle, the most urgent first.
 *
 * Each task has its place in the form. The ones that are on it keep theirs,
 * so that a correction finds them again; the rest come after the highest.
 */
final class TaskChecklist
{
    /** At least this many tasks are in sight; the ones that can wait are behind a fold. */
    private const SHOWN = 4;

    public function __construct(private readonly DueList $dueList)
    {
    }

    /**
     * @param Bike $bike
     * @param FormView $fields the tasks of the form
     * @param bool $withDue whether to say when each one is due; a correction is about the past
     * @return array{shown: list<array{task: Task, due: ?DueItem, field: ?FormView, place: int}>, more: list<array{task: Task, due: ?DueItem, field: ?FormView, place: int}>, open: list<FormView>}
     *         open: rows of the form in which no task is chosen yet
     */
    public function of(Bike $bike, FormView $fields, bool $withDue): array
    {
        $plan = [];
        foreach ($this->dueList->forBike($bike) as $item) {
            if ($item->isService()) {
                $plan[$item->task->getId()->toString()] = ['task' => $item->task, 'due' => $withDue ? $item : null];
            }
        }
        foreach ($bike->getServicePlan() as $entry) {
            if ($entry['enabled']) {
                $plan += [$entry['task']->getId()->toString() => ['task' => $entry['task'], 'due' => null]];
            }
        }

        $shown = [];
        $open = [];
        $next = 0;
        foreach ($fields as $place => $field) {
            $next = max($next, (int) $place + 1);
            $task = $field->vars['data']?->task;
            if (! $task instanceof Task) {
                $open[] = $field;
                continue;
            }
            $taskId = $task->getId()->toString();
            $shown[] = ['task' => $task, 'due' => $plan[$taskId]['due'] ?? null, 'field' => $field, 'place' => (int) $place];
            unset($plan[$taskId]);
        }

        $more = [];
        foreach ($plan as $row) {
            $row += ['field' => null, 'place' => $next++];
            if ($row['due']?->needsAttention() || ($withDue && count($shown) < self::SHOWN)) {
                $shown[] = $row;
            } else {
                $more[] = $row;
            }
        }

        return ['shown' => $shown, 'more' => $more, 'open' => $open];
    }
}
