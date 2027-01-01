<?php

namespace App\Rules;

use App\Models\Task;
use App\Models\TaskInventory;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;

/**
 * The selected inventories include those of the task that the user cannot
 * detach, because their checklist is filled.
 */
class KeepsFilledChecklists implements ValidationRule
{
    /**
     * Validate the empty values too: they detach every inventory.
     */
    public bool $implicit = true;

    public function __construct(private readonly ?Task $task) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $selectedIds = array_map(strval(...), array_filter(Arr::wrap($value), is_scalar(...)));

        $detachesFilledChecklist = $this->task?->task_inventories()->get()->contains(
            fn (TaskInventory $taskInventory): bool => ! in_array((string) $taskInventory->inventory_id, $selectedIds, true)
                && Gate::denies('detachInventory', [$this->task, $taskInventory]),
        );

        if ($detachesFilledChecklist) {
            $fail(__('Only the admins can remove an inventory with a filled checklist.'));
        }
    }
}
