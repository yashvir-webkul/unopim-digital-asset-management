<?php

declare(strict_types=1);

namespace Webkul\DAM\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Webkul\DAM\Enums\EventType;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Models\Directory;
use Webkul\DAM\Repositories\DirectoryRepository;
use Webkul\DAM\Traits\ActionRequest as ActionRequestTrait;
use Webkul\DAM\Traits\Directory as DirectoryTrait;

class MassMove implements ShouldQueue
{
    use ActionRequestTrait, DirectoryTrait, Queueable;

    private const int ASSET_CHUNK_SIZE = 500;

    public int $timeout = 3600;

    /**
     * Return the deadline for retrying the job.
     */
    public function retryUntil(): \DateTime
    {
        return now()->addSeconds(3600);
    }

    /**
     * Queue the selected assets and directories for moving.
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
     * Move selected assets and directories and track completed transfers.
     */
    public function handle(): void
    {
        if (! $this->checkedUser($this->userId)) {
            $this->markFailed(EventType::MASS_MOVE->value, $this->userId, trans('dam::app.admin.errors.401'));

            return;
        }

        try {
            $failed = false;
            $disk = Directory::getAssetDisk();
            $targetDirectory = Directory::findOrFail($this->targetId);
            $targetDirPath = sprintf('%s/%s', Directory::ASSETS_DIRECTORY, $targetDirectory->generatePath());

            $totalDirs = count($this->dirIds);
            $totalAssets = count($this->assetIds);
            $total = max(1, $totalAssets + $totalDirs);
            $done = 0;

            if ($this->assetIds !== []) {
                $pivotTable = (new Asset)->directories()->getTable();

                Directory::ensureLocalDirectory($targetDirPath);

                Asset::whereIn('id', $this->assetIds)
                    ->with(['directories:id,parent_id'])
                    ->chunkById(self::ASSET_CHUNK_SIZE, function (Collection $assets) use ($disk, $targetDirPath, $pivotTable, $targetDirectory, &$done, $total, &$failed): void {
                        $updates = [];

                        $names = $targetDirectory->availableAssetNames($assets->pluck('file_name')->all());

                        foreach ($assets as $index => $asset) {
                            if (! $asset->directories->first() || ! $asset->path) {
                                $failed = true;

                                continue;
                            }

                            $newName = $names[$index];
                            $newPath = $targetDirPath.'/'.$newName;

                            try {
                                if ($asset->path !== $newPath && ! Storage::disk($disk)->move($asset->path, $newPath)) {
                                    $failed = true;

                                    continue;
                                }

                                $updates[] = ['id' => $asset->id, 'path' => $newPath, 'file_name' => $newName];
                            } catch (\Throwable $e) {
                                $failed = true;
                                report($e);
                            }
                        }

                        if ($updates === []) {
                            return;
                        }

                        $successIds = array_column($updates, 'id');

                        DB::transaction(function () use ($pivotTable, $successIds, $updates): void {
                            DB::table($pivotTable)->whereIn('asset_id', $successIds)->delete();
                            DB::table($pivotTable)->insert(
                                array_map(fn (int $id): array => ['asset_id' => $id, 'directory_id' => $this->targetId], $successIds)
                            );

                            $assetTable = DB::getTablePrefix().(new Asset)->getTable();

                            $pathCase = 'CASE id';
                            $nameCase = 'CASE id';
                            $pathBindings = [];
                            $nameBindings = [];

                            foreach ($updates as $update) {
                                $pathCase .= ' WHEN ? THEN ?';
                                $nameCase .= ' WHEN ? THEN ?';
                                $pathBindings[] = $update['id'];
                                $pathBindings[] = $update['path'];
                                $nameBindings[] = $update['id'];
                                $nameBindings[] = $update['file_name'];
                            }

                            $pathCase .= ' END';
                            $nameCase .= ' END';

                            DB::update(
                                sprintf(
                                    'update %s set path = %s, file_name = %s where id in (%s)',
                                    $assetTable,
                                    $pathCase,
                                    $nameCase,
                                    implode(',', array_fill(0, count($successIds), '?'))
                                ),
                                array_merge($pathBindings, $nameBindings, $successIds)
                            );
                        });

                        $done += count($updates);
                        $this->updateProgress(
                            EventType::MASS_MOVE->value,
                            $this->userId,
                            (int) min(99, round($done / $total * 100))
                        );
                    });
            }

            if ($this->dirIds !== []) {
                $directoryRepository = resolve(DirectoryRepository::class);
                $directoryRepository->isDirectoryWritable($targetDirectory, 'move');

                $directories = Directory::whereIn('id', $this->dirIds)->get()->keyBy('id');

                foreach ($this->dirIds as $id) {
                    $directory = $directories->get($id);

                    if (! $directory || ! $directory->isDeletable()) {
                        continue;
                    }

                    if ($id === $this->targetId || $directory->isAncestorOf($targetDirectory)) {
                        continue;
                    }

                    DB::transaction(function () use ($directory, $targetDirectory, $directoryRepository): void {
                        $oldPath = $directory->generatePath();
                        $directory->name = $this->setDirectoryNameForCopy($directory->name, $this->targetId);
                        $directory->appendToNode($targetDirectory)->save();

                        $directoryRepository->moveDirectoryAssets($directory->refresh(), $oldPath);
                    });

                    $done++;
                    $this->updateProgress(
                        EventType::MASS_MOVE->value,
                        $this->userId,
                        (int) min(99, round($done / $total * 100))
                    );
                }
            }

            if ($failed) {
                throw new \RuntimeException(trans('dam::app.admin.dam.asset.datagrid.file-process-failed'));
            }

            $this->completed(EventType::MASS_MOVE->value, $this->userId);
            $this->clearProgress(EventType::MASS_MOVE->value, $this->userId);
        } catch (\Throwable $e) {
            $this->failed($e);
        }
    }

    /**
     * Record the failure and clear the transfer progress.
     */
    public function failed(\Throwable $e): void
    {
        $this->markFailed(EventType::MASS_MOVE->value, $this->userId, $e->getMessage());
        $this->clearProgress(EventType::MASS_MOVE->value, $this->userId);
    }
}
