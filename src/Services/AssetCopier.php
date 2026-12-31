<?php

declare(strict_types=1);

namespace Webkul\DAM\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Webkul\DAM\Filesystem\PendingFileDeletion;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Models\Directory;

class AssetCopier
{
    private const int BATCH_SIZE = 500;

    /**
     * Copy a directory subtree into an existing target directory.
     */
    public function copyDirectory(Directory $source, Directory $target, ?callable $onBatch = null, int $depth = 0, ?PendingFileDeletion $rollback = null): void
    {
        if ($depth > 100) {
            throw new \RuntimeException(trans('dam::app.admin.dam.index.directory.cannot-copy'));
        }

        $assets = Asset::whereHas('directories', fn (Builder $query): Builder => $query->whereKey($source->id));
        $this->copyAssets($assets, $target, $onBatch, $rollback);

        foreach ($source->children()->lazyById(self::BATCH_SIZE) as $child) {
            $newChild = Directory::create(['name' => $child->name, 'parent_id' => $target->id]);
            $this->copyDirectory($child, $newChild, $onBatch, $depth + 1, $rollback);
        }
    }

    /**
     * Copy assets in batches and link successful copies to the target directory.
     */
    public function copyAssets(Builder $query, Directory $target, ?callable $onBatch = null, ?PendingFileDeletion $rollback = null): void
    {
        $disk = Storage::disk(Directory::getAssetDisk());
        $path = Directory::ASSETS_DIRECTORY.'/'.$target->generatePath();
        Directory::ensureLocalDirectory($path);
        $table = (new Asset)->getTable();
        $failed = false;

        $query->chunkById(self::BATCH_SIZE, function (Collection $assets) use ($target, $path, $disk, $table, $onBatch, $rollback, &$failed): void {
            $rows = [];
            $names = $target->availableAssetNames($assets->pluck('file_name')->all());
            $now = now();

            foreach ($assets as $index => $asset) {
                $destination = $path.'/'.$names[$index];

                try {
                    if (! $asset->path || ! $disk->copy($asset->path, $destination)) {
                        $failed = true;

                        continue;
                    }
                } catch (\Throwable $exception) {
                    report($exception);
                    $failed = true;

                    continue;
                }

                $rollback?->add($destination);
                $rows[] = [
                    'file_name'  => $names[$index],
                    'file_type'  => $asset->file_type,
                    'extension'  => $asset->extension,
                    'file_size'  => $asset->file_size,
                    'path'       => $destination,
                    'mime_type'  => $asset->mime_type,
                    'meta_data'  => $asset->getRawOriginal('meta_data'),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            if ($rows === []) {
                return;
            }

            DB::transaction(function () use ($table, $rows, $target): void {
                DB::table($table)->insert($rows);
                $ids = DB::table($table)->whereIn('path', array_column($rows, 'path'))->pluck('id');
                $target->assets()->attach($ids);
            });

            if ($onBatch) {
                $onBatch(count($rows));
            }
        });

        if ($failed) {
            throw new \RuntimeException(trans('dam::app.admin.dam.asset.datagrid.file-process-failed'));
        }
    }
}
