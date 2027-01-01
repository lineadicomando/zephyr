<?php

namespace App\Models\Concerns;

use App\Models\TaskInventory;
use App\Services\Checklists\ChecklistPhotoStorage;
use Illuminate\Database\Eloquent\Builder;

/**
 * Delete the photos of the checklists deleted with the model. The paths are
 * read before the deletion, as the database deletes the answers in cascade.
 */
trait DeletesChecklistPhotos
{
    /**
     * @var list<string>
     */
    private array $checklistPhotosToDelete = [];

    /**
     * Checklists deleted with the model.
     *
     * @return Builder<TaskInventory>
     */
    abstract protected function checklistsDeletedWithModel(): Builder;

    protected static function bootDeletesChecklistPhotos(): void
    {
        static::deleting(function (self $model): void {
            $model->checklistPhotosToDelete = app(ChecklistPhotoStorage::class)->paths($model->checklistsDeletedWithModel());
        });

        static::deleted(function (self $model): void {
            app(ChecklistPhotoStorage::class)->deleteAfterCommit($model->checklistPhotosToDelete);
        });
    }
}
