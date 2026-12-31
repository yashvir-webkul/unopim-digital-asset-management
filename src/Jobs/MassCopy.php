<?php

declare(strict_types=1);

namespace Webkul\DAM\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Webkul\DAM\Enums\EventType;
use Webkul\DAM\Helpers\DashboardStats;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Models\Directory;
use Webkul\DAM\Repositories\DirectoryRepository;
use Webkul\DAM\Services\AssetCopier;
use Webkul\DAM\Traits\ActionRequest as ActionRequestTrait;

class MassCopy implements ShouldQueue
{
    use ActionRequestTrait, Queueable;

    private const int DIRECTORY_CHUNK_SIZE = 500;

    public int $timeout = 3600;

    public int $tries = 1;

    private int $progressTotal = 0;

    private int $progressDone = 0;

    /**
     * Return the deadline for retrying the job.
     */
    public function retryUntil(): \DateTime
    {
        return now()->addSeconds(3600);
    }

    /**
     * Queue the selected assets and directories for copying.
     */
    public function __construct(
        protected array $assetIds,
        protected array $dirIds,
        protected int $targetId,
        protected int $userId
    ) {
        $this->queue = config('dam.queues.bulk');
    }

    /**
     * Copy selected assets and directories and track progress by asset.
     */
    public function handle(): void
    {
        if (! $this->checkedUser($this->userId)) {
            $this->markFailed(EventType::MASS_COPY->value, $this->userId, trans('dam::app.admin.errors.401'));
            $this->clearProgress(EventType::MASS_COPY->value, $this->userId);

            return;
        }

        try {
            $copier = resolve(AssetCopier::class);
            $targetDirectory = Directory::findOrFail($this->targetId);

            $copyableSources = [];
            $this->progressTotal = count($this->assetIds);
            $this->progressDone = 0;
            $repository = resolve(DirectoryRepository::class);

            foreach (array_chunk($this->dirIds, self::DIRECTORY_CHUNK_SIZE) as $ids) {
                $sources = Directory::whereKey($ids)->get()->filter->isCopyable()->keyBy('id');
                $copyableSources += $sources->all();
                $this->progressTotal += array_sum($repository->getSubtreeAssetCounts($sources->modelKeys()));
            }

            $this->progressTotal = max(1, $this->progressTotal);

            $onBatch = function (int $count): void {
                $this->progressDone += $count;
                $this->updateProgress(
                    EventType::MASS_COPY->value,
                    $this->userId,
                    (int) min(99, round($this->progressDone / $this->progressTotal * 100))
                );
            };

            if ($this->assetIds !== []) {
                $copier->copyAssets(Asset::whereIn('id', $this->assetIds), $targetDirectory, $onBatch);
            }

            foreach ($this->dirIds as $id) {
                $source = $copyableSources[$id] ?? null;

                if (! $source) {
                    continue;
                }

                if ($targetDirectory->id === $source->id || $targetDirectory->isDescendantOf($source)) {
                    throw new \RuntimeException(trans('dam::app.admin.dam.index.directory.cannot-copy'));
                }

                $newName = Directory::uniqueName($source->name, $this->targetId);

                $newRoot = Directory::create(['name' => $newName, 'parent_id' => $this->targetId]);
                $copier->copyDirectory($source, $newRoot, $onBatch);
            }

            DashboardStats::invalidate();

            $this->completed(EventType::MASS_COPY->value, $this->userId);
            $this->clearProgress(EventType::MASS_COPY->value, $this->userId);
        } catch (\Throwable $e) {
            $this->failed($e);
        }
    }

    /**
     * Record the failure and clear the transfer progress.
     */
    public function failed(\Throwable $e): void
    {
        $this->markFailed(EventType::MASS_COPY->value, $this->userId, $e->getMessage());
        $this->clearProgress(EventType::MASS_COPY->value, $this->userId);
    }
}
