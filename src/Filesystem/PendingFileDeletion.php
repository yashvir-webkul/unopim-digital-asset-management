<?php

declare(strict_types=1);

namespace Webkul\DAM\Filesystem;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use SplTempFileObject;

final readonly class PendingFileDeletion
{
    /**
     * Prepare a temporary stream for paths on the selected disk.
     */
    public function __construct(
        private string $disk,
        private SplTempFileObject $paths = new SplTempFileObject
    ) {}

    /**
     * Queue a path for deletion.
     */
    public function add(string $path): void
    {
        $line = json_encode($path, JSON_THROW_ON_ERROR)."\n";

        if ($this->paths->fwrite($line) !== strlen($line)) {
            throw new \RuntimeException(trans('dam::app.admin.dam.asset.datagrid.file-process-failed'));
        }
    }

    /**
     * Delete the queued files and report individual failures.
     */
    public function delete(): void
    {
        $storage = Storage::disk($this->disk);

        foreach ($this->paths as $line) {
            if ($line === '') {
                continue;
            }

            $path = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

            try {
                if (! $storage->delete($path)) {
                    Log::warning('DAM file cleanup failed', ['path' => $path]);
                }
            } catch (\Throwable $exception) {
                report($exception);
            }
        }
    }
}
