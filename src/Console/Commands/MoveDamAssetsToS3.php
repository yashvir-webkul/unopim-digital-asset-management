<?php

namespace Webkul\DAM\Console\Commands;

use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Models\Directory;
use Webkul\User\Models\Admin;

#[Signature('unopim:dam:move-asset-to-s3')]
class MoveDamAssetsToS3 extends Command
{
    private const int BATCH_SIZE = 500;

    /**
     * Return the localized migration description.
     */
    public function getDescription(): string
    {
        return trans('dam::app.s3.description');
    }

    /**
     * Authenticate the administrator and collect migration options.
     */
    public function handle(): int
    {
        $email = $this->ask(trans('dam::app.s3.email'));
        $password = $this->secret(trans('dam::app.s3.password'));
        $onlyNew = $this->confirm(trans('dam::app.s3.new'));
        $delete = $this->confirm(trans('dam::app.s3.delete'));

        $admin = Admin::where('email', $email)->first();

        if (! $admin || ! Hash::check($password, $admin->password)) {
            $this->error(trans('dam::app.s3.denied'));

            return self::FAILURE;
        }

        return $this->moveAssetsToS3($delete, $onlyNew);
    }

    /**
     * Stream assets to S3 in batches and report any failures.
     */
    public function moveAssetsToS3(bool $delete, bool $migrateNew): int
    {
        $this->info($this->getDescription());
        $assets = DB::table((new Asset)->getTable());
        $progress = $this->output->createProgressBar($assets->count());
        $progress->start();
        $failed = false;
        $deleted = false;

        foreach ($assets->lazyById(self::BATCH_SIZE) as $asset) {
            try {
                if ($this->migrateAsset($asset, $delete, $migrateNew)) {
                    $deleted = true;
                }
            } catch (Throwable $exception) {
                report($exception);
                $failed = true;
                $this->error(trans('dam::app.s3.failed', ['id' => $asset->id]));
            }

            $progress->advance();
        }

        $progress->finish();
        $this->newLine();

        if ($failed) {
            return self::FAILURE;
        }

        if ($deleted) {
            $this->info(trans('dam::app.s3.deleted'));
        }

        $this->info(trans('dam::app.s3.done'));

        return self::SUCCESS;
    }

    /**
     * Migrate an asset and its cover and report whether any local files were deleted.
     *
     * Check each S3 key directly because the connector can cache prefix listings.
     */
    private function migrateAsset(object $asset, bool $delete, bool $onlyNew): bool
    {
        $local = Storage::disk(Directory::ASSETS_DISK_PRIVATE);
        $paths = array_filter([$asset->path, $this->extractCoverArtPath($asset)]);
        $deleted = false;

        foreach (array_unique($paths) as $path) {
            if (! $local->exists($path)) {
                Log::warning('DAM migration source missing', ['asset_id' => $asset->id, 'path' => $path]);

                continue;
            }

            if ($onlyNew && Storage::disk(Directory::ASSETS_DISK_AWS)->fileExists($path)) {
                continue;
            }

            $this->upload($path);

            if (! $delete) {
                continue;
            }

            $files = $path === $asset->path
                ? [$path, 'preview/1356/'.$path, 'thumbnails/'.$path]
                : [$path];

            if (! $local->delete($files)) {
                throw new RuntimeException(trans('dam::app.admin.dam.asset.datagrid.file-process-failed'));
            }

            $deleted = true;
        }

        return $deleted;
    }

    /**
     * Upload a local file to S3 and close its stream.
     */
    private function upload(string $path): void
    {
        $stream = Storage::disk(Directory::ASSETS_DISK_PRIVATE)->readStream($path);

        try {
            if (! is_resource($stream) || ! Storage::disk(Directory::ASSETS_DISK_AWS)->put($path, $stream)) {
                throw new RuntimeException(trans('dam::app.admin.dam.asset.datagrid.storage-upload-failed', ['name' => $path]));
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Read the cover art path from the asset metadata.
     */
    protected function extractCoverArtPath(object $asset): ?string
    {
        $meta = $asset->meta_data ?? null;

        if (is_string($meta)) {
            $meta = json_decode($meta, true);
        }

        if (! is_array($meta)) {
            return null;
        }

        $path = $meta['cover_art_path'] ?? null;

        return is_string($path) && $path !== '' ? $path : null;
    }
}
