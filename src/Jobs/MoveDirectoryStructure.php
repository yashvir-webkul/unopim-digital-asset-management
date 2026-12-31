<?php

namespace Webkul\DAM\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Webkul\DAM\Enums\EventType;
use Webkul\DAM\Models\Directory as ModelDirectory;
use Webkul\DAM\Repositories\DirectoryRepository;
use Webkul\DAM\Traits\ActionRequest as ActionRequestTrait;
use Webkul\DAM\Traits\Directory as DirectoryTrait;

class MoveDirectoryStructure implements ShouldQueue
{
    use ActionRequestTrait, DirectoryTrait, Queueable;

    public int $timeout = 3600;

    /**
     * Set the source directory and its new parent.
     */
    public function __construct(protected int $directoryId, protected int $newParentId, protected int $userId)
    {
        $this->queue = config('dam.queues.bulk');
    }

    /**
     * Move the directory and update its descendant asset paths.
     */
    public function handle(): void
    {
        throw_unless($this->checkedUser($this->userId), \Exception::class, trans('dam::app.admin.errors.401'));

        $directoryRepository = resolve(DirectoryRepository::class);

        $directory = $directoryRepository->find($this->directoryId);

        if (! $directory) {
            throw new \Exception(trans('dam::app.admin.dam.index.directory.not-found'));
        }

        $oldRelativePath = $directory->generatePath();

        $name = $this->setDirectoryNameForCopy($directory->name, $this->newParentId);

        $newParentDirectory = $directoryRepository->find($this->newParentId);

        if (! $newParentDirectory || $newParentDirectory->isDescendantOf($directory) || $directory->id === $newParentDirectory->id) {
            throw new \Exception(trans('dam::app.admin.dam.index.directory.cannot-move'));
        }

        $directoryRepository->isDirectoryWritable($newParentDirectory, 'move');

        DB::transaction(function () use ($directory, $newParentDirectory, $name, $directoryRepository, $oldRelativePath): void {
            $directory->name = $name;
            $directory->parent()->associate($newParentDirectory)->save();
            $this->rebuildDescendantNodes($directory);

            $directoryRepository->moveDirectoryAssets($directory->refresh(), $oldRelativePath);
        });

        $this->completed(EventType::MOVE_DIRECTORY_STRUCTURE->value, $this->userId);
    }

    /**
     * Record the directory move failure.
     */
    public function failed(\Throwable $exception): void
    {
        $this->markFailed(EventType::MOVE_DIRECTORY_STRUCTURE->value, $this->userId, $exception->getMessage());
    }

    /**
     * Reattach descendants to their parents in breadth-first order.
     */
    private function rebuildDescendantNodes(ModelDirectory $root): void
    {
        $queue = [];

        foreach ($root->children as $child) {
            $queue[] = [$child, $root];
        }

        while ($queue !== []) {
            [$node, $parent] = array_shift($queue);

            $node->appendToNode($parent)->save();

            foreach ($node->children as $grandchild) {
                $queue[] = [$grandchild, $node];
            }
        }
    }
}
