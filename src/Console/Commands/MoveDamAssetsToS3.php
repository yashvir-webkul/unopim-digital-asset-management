<?php

namespace Webkul\DAM\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Helper\ProgressBar;
use Webkul\User\Models\Admin;

class MoveDamAssetsToS3 extends Command
{
    protected $signature = 'unopim:dam:move-asset-to-s3';

    public function getDescription(): string
    {
        return trans('dam::app.s3.description');
    }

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

    public function moveAssetsToS3(bool $delete, bool $migrateNew): int
    {
        $this->info($this->getDescription());
        $progress = new ProgressBar($this->output, DB::table('dam_assets')->count());
        $progress->start();
        $failed = false;
        $deleted = false;

        foreach (DB::table('dam_assets')->lazyById(500) as $asset) {
            try {
                $paths = array_filter([$asset->path, $this->extractCoverArtPath($asset)]);

                foreach (array_unique($paths) as $path) {
                    if (! Storage::disk('private')->exists($path)) {
                        Log::warning('DAM migration source missing', ['asset_id' => $asset->id, 'path' => $path]);

                        continue;
                    }

                    // Check the object directly because the connector may cache prefix listings.
                    if ($migrateNew && Storage::disk('s3')->fileExists($path)) {
                        continue;
                    }

                    $this->upload($path);

                    if ($delete) {
                        $files = $path === $asset->path
                            ? [$path, 'preview/1356/'.$path, 'thumbnails/'.$path]
                            : [$path];

                        if (! Storage::disk('private')->delete($files)) {
                            throw new \RuntimeException(trans('dam::app.admin.dam.asset.datagrid.file-process-failed'));
                        }

                        $deleted = true;
                    }
                }
            } catch (\Throwable $exception) {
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

    private function upload(string $path): void
    {
        $stream = Storage::disk('private')->readStream($path);

        try {
            if (! is_resource($stream) || ! Storage::disk('s3')->put($path, $stream)) {
                throw new \RuntimeException(trans('dam::app.admin.dam.asset.datagrid.storage-upload-failed', ['name' => $path]));
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    protected function extractCoverArtPath($asset): ?string
    {
        $meta = $asset->meta_data ?? null;
        if (! $meta) {
            return null;
        }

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
