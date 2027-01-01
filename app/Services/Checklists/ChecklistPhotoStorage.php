<?php

namespace App\Services\Checklists;

use App\Models\ChecklistResult;
use App\Models\TaskInventory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Files of the photos attached to the checklists and to their answers.
 */
class ChecklistPhotoStorage
{
    /**
     * Private disk: the files are served by signed temporary URLs.
     */
    public const DISK = 'local';

    public const DIRECTORY = 'checklists';

    /**
     * Paths of the photos saved for the checklists, answers included.
     *
     * @param  Builder<TaskInventory>  $checklists
     * @return list<string>
     */
    public function paths(Builder $checklists): array
    {
        return $checklists
            ->with('results')
            ->get()
            ->flatMap(fn (TaskInventory $checklist): array => [
                ...$checklist->photos ?? [],
                ...$checklist->results->flatMap(fn (ChecklistResult $result): array => $result->photos ?? []),
            ])
            ->values()
            ->all();
    }

    /**
     * Delete the files once the current transaction is committed. The disk
     * also holds other files, e.g. the backups: only the photos are deleted.
     *
     * @param  array<int, string>  $paths
     */
    public function deleteAfterCommit(array $paths): void
    {
        $photos = array_values(array_filter(
            $paths,
            fn (string $path): bool => Str::startsWith($path, self::DIRECTORY.'/') && ! Str::contains($path, '..'),
        ));

        if ($photos === []) {
            return;
        }

        DB::afterCommit(fn (): bool => Storage::disk(self::DISK)->delete($photos));
    }
}
