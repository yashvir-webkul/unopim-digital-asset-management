<?php

namespace Webkul\DAM\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Facades\Storage;
use Kalnoy\Nestedset\NodeTrait;
use Webkul\DAM\Contracts\Directory as DirectoryContract;
use Webkul\DAM\Database\Eloquent\Builder;
use Webkul\DAM\Database\Factories\DirectoryFactory;

#[Fillable(['name', 'parent_id'])]
#[Table(name: 'dam_directories')]
class Directory extends Model implements DirectoryContract
{
    use HasFactory;
    use NodeTrait;

    const ASSETS_DIRECTORY = 'assets';

    const ASSETS_DISK_PRIVATE = 'private';

    const ASSETS_DISK_AWS = 's3';

    const NON_DELETABLE_DRECTORIES = [1];

    /**
     * Get the assets assigned to this directory.
     *
     * @return BelongsToMany<Asset, $this, Pivot>
     */
    public function assets(): BelongsToMany
    {
        return $this->belongsToMany(Asset::class, 'dam_asset_directory');
    }

    /**
     * Get the parent directory.
     *
     * @return BelongsTo<Directory, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Directory::class, 'parent_id');
    }

    /**
     * Get the immediate subdirectories.
     *
     * @return HasMany<Directory, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(Directory::class, 'parent_id');
    }

    /**
     * Get the shares targeting this directory.
     *
     * @return HasMany<Share, $this>
     */
    public function shares(): HasMany
    {
        return $this->hasMany(Share::class, 'target_id')
            ->where('share_type', Share::TYPE_DIRECTORY);
    }

    /**
     * Check whether the directory can be deleted.
     */
    public function isDeletable(): bool
    {
        return ! in_array($this->id, self::NON_DELETABLE_DRECTORIES);
    }

    /**
     * Check whether the directory can be copied.
     */
    public function isCopyable(): bool
    {
        return ! in_array($this->id, self::NON_DELETABLE_DRECTORIES);
    }

    protected static function newFactory(): Factory
    {
        return DirectoryFactory::new();
    }

    public function newEloquentBuilder(mixed $query): Builder
    {
        return new Builder($query);
    }

    public function generatePath(): string
    {
        $path = [];

        foreach ($this->ancestorsAndSelfAndDefaultOrder($this->id) as $directory) {
            $path[] = $directory->name;
        }

        return implode('/', $path);
    }

    public static function getAssetDisk(): string
    {
        $disk = config('filesystems.default');

        if ($disk === self::ASSETS_DISK_AWS) {
            return self::ASSETS_DISK_AWS;
        }

        return self::ASSETS_DISK_PRIVATE;
    }

    /**
     * Create the directory on local storage only.
     *
     * S3 prefixes are implicit. Writing a directory marker can overwrite a same-named object.
     */
    public static function ensureLocalDirectory(string $path): void
    {
        if (self::getAssetDisk() === self::ASSETS_DISK_PRIVATE) {
            Storage::disk(self::ASSETS_DISK_PRIVATE)->makeDirectory($path);
        }
    }

    public function privateSupport(string $path, string $disk): bool
    {
        try {
            $path = Storage::disk($disk)->path($path);

            return is_writable($path);
        } catch (\Throwable) {
            return false;
        }
    }

    public function awsSupport(string $path, string $disk): bool
    {
        $uniqueFileName = uniqid('writetest_').'.txt';
        $fullPath = trim($path, '/').'/'.$uniqueFileName;
        $tempContent = 'test';

        try {
            Storage::disk($disk)->put($fullPath, $tempContent);
            Storage::disk($disk)->delete($fullPath);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function isWritable(string $path): bool
    {
        $disk = self::getAssetDisk();

        if ($disk === self::ASSETS_DISK_AWS) {
            return $this->awsSupport($path, $disk);
        }

        return $this->privateSupport($path, $disk);
    }

    /**
     * Reserve unique filenames for a batch in the original input order.
     */
    public function availableAssetNames(array $names): array
    {
        $pending = $names;
        $reserved = [];
        $attempt = 0;

        while ($pending !== []) {
            $existing = $this->assets()->whereIn('file_name', $pending)->pluck('file_name')->flip();
            $suffix = $attempt === 0 ? ' (copy)' : ' (copy) ('.$attempt.')';

            foreach ($pending as $index => $candidate) {
                if (! isset($reserved[$candidate]) && ! $existing->has($candidate)) {
                    $reserved[$candidate] = true;
                    $names[$index] = $candidate;
                    unset($pending[$index]);

                    continue;
                }

                $extension = pathinfo($names[$index], PATHINFO_EXTENSION);
                $pending[$index] = pathinfo($names[$index], PATHINFO_FILENAME).$suffix.($extension ? '.'.$extension : '');
            }

            $attempt++;
        }

        return $names;
    }

    public static function uniqueName(string $name, int $parentId): string
    {
        if (! static::where('name', $name)->where('parent_id', $parentId)->exists()) {
            return $name;
        }

        $candidate = $name.' (copy)';
        if (! static::where('name', $candidate)->where('parent_id', $parentId)->exists()) {
            return $candidate;
        }

        $i = 1;
        do {
            $candidate = $name.' (copy) ('.$i.')';
            $i++;
        } while (static::where('name', $candidate)->where('parent_id', $parentId)->exists());

        return $candidate;
    }
}
