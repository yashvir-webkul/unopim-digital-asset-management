<?php

declare(strict_types=1);

namespace Webkul\DAM\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Webkul\DAM\Enums\EventType;
use Webkul\DAM\Filesystem\PendingFileDeletion;
use Webkul\DAM\Helpers\DashboardStats;
use Webkul\DAM\Models\Directory;
use Webkul\DAM\Services\AssetCopier;
use Webkul\DAM\Traits\ActionRequest as ActionRequestTrait;

class CopyDirectory implements ShouldQueue
{
    use ActionRequestTrait, Queueable;

    public int $timeout = 3600;

    /**
     * Set the source and target directories for the copy.
     */
    public function __construct(
        protected int $sourceId,
        protected int $targetId,
        protected int $userId
    ) {
        $this->queue = config('dam.queues.bulk');
    }

    /**
     * Copy a directory and clean up newly written files on rollback.
     */
    public function handle(): void
    {
        if (! $this->checkedUser($this->userId)) {
            $this->markFailed(EventType::COPY_DIRECTORY->value, $this->userId, trans('dam::app.admin.errors.401'));

            return;
        }

        try {
            $source = Directory::findOrFail($this->sourceId);
            $target = Directory::findOrFail($this->targetId);

            if ($target->id === $source->id || $target->isDescendantOf($source)) {
                throw new \RuntimeException(trans('dam::app.admin.dam.index.directory.cannot-copy'));
            }

            $newName = Directory::uniqueName($source->name, $this->targetId);

            DB::transaction(function () use ($source, $newName): void {
                $rollback = new PendingFileDeletion(Directory::getAssetDisk());
                DB::afterRollBack($rollback->delete(...));

                $newRoot = Directory::create(['name' => $newName, 'parent_id' => $this->targetId]);
                resolve(AssetCopier::class)->copyDirectory($source, $newRoot, rollback: $rollback);
            });

            DashboardStats::invalidate();

            $this->completed(EventType::COPY_DIRECTORY->value, $this->userId);
        } catch (\Throwable $e) {
            $this->markFailed(EventType::COPY_DIRECTORY->value, $this->userId, $e->getMessage());
        }
    }
}
