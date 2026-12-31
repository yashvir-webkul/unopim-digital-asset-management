<?php

declare(strict_types=1);

namespace Webkul\DAM\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Webkul\DAM\Enums\EventType;
use Webkul\DAM\Helpers\DashboardStats;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Models\Directory;
use Webkul\DAM\Services\AssetCopier;
use Webkul\DAM\Traits\ActionRequest as ActionRequestTrait;

class MassCopy implements ShouldQueue
{
    use ActionRequestTrait, Queueable;

    public int $timeout = 3600;

    public int $tries = 1;

    public function retryUntil(): \DateTime
    {
        return now()->addSeconds(3600);
    }

    private int $progressTotal = 0;

    private int $progressDone = 0;

    public function __construct(
        protected array $assetIds,
        protected array $dirIds,
        protected int $targetId,
        protected int $userId
    ) {
        $this->queue = config('dam.queues.bulk');
    }

    public function handle(): void
    {
        if (! $this->checkedUser($this->userId)) {
            $this->markFailed(EventType::MASS_COPY->value, $this->userId, 'User not found');
            $this->clearProgress(EventType::MASS_COPY->value, $this->userId);

            return;
        }

        try {
            $copier = resolve(AssetCopier::class);
            $targetDirectory = Directory::findOrFail($this->targetId);

            $copyableSources = [];
            $this->progressTotal = count($this->assetIds);
            $this->progressDone = 0;
            $dirTable = (new Directory)->getTable();
            $pivotTable = (new Asset)->directories()->getTable();

            foreach ($this->dirIds as $id) {
                $src = Directory::find($id);

                if (! $src || ! $src->isCopyable()) {
                    continue;
                }

                $copyableSources[$id] = $src;

                $this->progressTotal += DB::table($pivotTable)
                    ->join($dirTable, "{$dirTable}.id", '=', "{$pivotTable}.directory_id")
                    ->where("{$dirTable}._lft", '>=', $src->_lft)
                    ->where("{$dirTable}._rgt", '<=', $src->_rgt)
                    ->distinct()
                    ->count("{$pivotTable}.asset_id");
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

            if ($this->assetIds) {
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
            $this->markFailed(EventType::MASS_COPY->value, $this->userId, $e->getMessage());
            $this->clearProgress(EventType::MASS_COPY->value, $this->userId);
        }
    }

    public function failed(\Throwable $e): void
    {
        $this->markFailed(EventType::MASS_COPY->value, $this->userId, $e->getMessage());
        $this->clearProgress(EventType::MASS_COPY->value, $this->userId);
    }
}
