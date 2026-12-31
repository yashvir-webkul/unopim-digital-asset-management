<?php

namespace Webkul\DAM\Repositories;

use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Webkul\Core\Eloquent\Repository;
use Webkul\DAM\Filesystem\PendingFileDeletion;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Models\Directory;
use Webkul\DAM\Services\DirectoryPermissionService;

class DirectoryRepository extends Repository
{
    public const DEFAULT_TREE_PAGE_SIZE = 100;

    protected $copyDirectory;

    public function model(): string
    {
        return Directory::class;
    }

    public function findWithChildren($id)
    {
        return Directory::with('children')->find($id);
    }

    public function create(array $data)
    {
        $parentDirectory = $this->find($data['parent_id']);

        $this->isDirectoryWritable($parentDirectory, 'create');

        $directory = parent::create($data);
        $newPath = $directory->generatePath();

        $this->createDirectoryWithStorage($newPath);

        return $directory;
    }

    /**
     * Update a directory and move its assets in the same transaction.
     */
    public function update(array $data, mixed $id): Directory
    {
        $oldDirectory = $this->find($id);

        $oldPath = $oldDirectory->generatePath();

        $hasParent = (bool) $oldDirectory->parent;

        $this->isDirectoryWritable($hasParent ? $oldDirectory->parent : $oldDirectory, 'rename', $hasParent);

        return DB::transaction(function () use ($data, $id, $oldPath): Directory {
            $directory = parent::update($data, $id);
            $this->moveDirectoryAssets($directory, $oldPath);

            return $directory;
        });
    }

    public function delete($id)
    {
        $directory = $this->find($id);

        $this->isDirectoryWritable($directory, 'delete');

        $path = $directory->generatePath();

        $deleted = parent::delete($id);

        $this->deleteDirectoryWithStorage($path);

        return $deleted;
    }

    public function copy($copyId, $parentId)
    {
        $directory = $this->find($copyId);
        $parentDirectory = $this->find($parentId);

        $this->copyWithChildren($directory, $parentId);

        $newDirectory = $this->copyDirectory;

        $this->copyDirectoryWithStorage($parentDirectory->generatePath(), $directory->generatePath());

        return $this->findWithChildren($newDirectory->id);
    }

    public function copyWithChildren($directory, $newParentId = null)
    {
        $childrens = $directory->children()->get();

        $newDirectory = $directory->replicate();
        $newDirectory->parent_id = $newParentId;
        $newDirectory->save();
        if (! $this->copyDirectory) {
            $this->copyDirectory = $newDirectory;
        }

        foreach ($childrens as $childNode) {
            $this->copyWithChildren($childNode, $newDirectory->id);
        }

        return $newDirectory;
    }

    /**
     * Move directory contents and rewrite the asset paths in the subtree.
     */
    public function moveDirectoryAssets(Directory $directory, string $oldPath): void
    {
        $newPath = $directory->generatePath();

        if ($newPath === $oldPath) {
            return;
        }

        $oldPrefix = Directory::ASSETS_DIRECTORY.'/'.$oldPath.'/';
        $newPrefix = Directory::ASSETS_DIRECTORY.'/'.$newPath.'/';

        $this->createDirectoryWithStorage($newPath, $oldPath);

        $pivot = (new Asset)->directories()->getTable();
        $assetIds = DB::table($pivot.' as links')
            ->join($directory->getTable().' as dirs', 'dirs.id', '=', 'links.directory_id')
            ->whereBetween('dirs._lft', [$directory->_lft, $directory->_rgt])
            ->select('links.asset_id');

        $connection = DB::getPdo();

        DB::table((new Asset)->getTable())
            ->whereIn('id', $assetIds)
            ->whereRaw('LEFT(path, CHAR_LENGTH(?)) = ?', [$oldPrefix, $oldPrefix])
            ->update([
                'path' => DB::raw('CONCAT('.$connection->quote($newPrefix).', SUBSTRING(path, CHAR_LENGTH('.$connection->quote($oldPrefix).') + 1))'),
            ]);
    }

    /**
     * Create the directory or move its contents from the previous path.
     */
    public function createDirectoryWithStorage(string $newPath, ?string $oldPath = null): void
    {
        $newDirectory = sprintf('%s/%s', Directory::ASSETS_DIRECTORY, $newPath);
        $disk = Directory::getAssetDisk();

        if (self::hasDotSegment($newPath)) {
            Log::warning('DAM: skipped storage for a directory path with a "." or ".." segment.', ['path' => $newPath]);

            return;
        }

        if ($oldPath === $newPath) {
            return;
        }

        if (! $oldPath) {
            Directory::ensureLocalDirectory($newDirectory);

            return;
        }

        $oldDirectory = sprintf('%s/%s', Directory::ASSETS_DIRECTORY, $oldPath);

        if (self::hasDotSegment($oldPath)) {
            $this->moveLegacyDotDirectoryAssets($disk, $oldDirectory, $newDirectory);

            return;
        }

        if ($disk === Directory::ASSETS_DISK_AWS) {
            $storage = Storage::disk($disk);

            $sources = new PendingFileDeletion($disk);

            foreach ($storage->getDriver()->listContents($oldDirectory, true) as $file) {
                if (! $file->isFile()) {
                    continue;
                }

                $target = $newDirectory.substr($file->path(), strlen($oldDirectory));

                if (! $storage->copy($file->path(), $target)) {
                    throw new \RuntimeException(trans('dam::app.admin.dam.index.directory.cannot-move'));
                }
                $sources->add($file->path());
            }

            DB::afterCommit($sources->delete(...));

            return;
        }

        if (Storage::disk($disk)->exists($oldDirectory)) {
            if (! Storage::disk($disk)->move($oldDirectory, $newDirectory)) {
                throw new \RuntimeException(trans('dam::app.admin.dam.index.directory.cannot-move'));
            }
        } else {
            Directory::ensureLocalDirectory($newDirectory);
        }
    }

    /**
     * Delete the directory contents even when S3 has no directory marker.
     */
    public function deleteDirectoryWithStorage(string $path): void
    {
        $directory = sprintf('%s/%s', Directory::ASSETS_DIRECTORY, $path);
        $disk = Directory::getAssetDisk();

        if (self::hasDotSegment($path)) {
            Log::warning('DAM: refused to delete storage for a directory path with a "." or ".." segment.', ['path' => $path]);

            return;
        }

        if (Storage::disk($disk)->directoryExists($directory)) {
            Storage::disk($disk)->deleteDirectory($directory);
        }
    }

    /**
     * Whether a relative directory path has a "." or ".." segment, which the filesystem resolves to the directory itself or its parent.
     */
    public static function hasDotSegment(?string $path): bool
    {
        return array_any(
            explode('/', str_replace('\\', '/', (string) $path)),
            fn (string $segment): bool => $segment === '.' || $segment === '..',
        );
    }

    /**
     * A legacy "."/".." directory has no storage folder of its own: its files sit in the folder the segment resolves to,
     * so move only this directory's asset files rather than that whole folder.
     */
    protected function moveLegacyDotDirectoryAssets(string $disk, string $oldDirectory, string $newDirectory): void
    {
        Directory::ensureLocalDirectory($newDirectory);

        Asset::where('path', 'like', str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $oldDirectory).'/%')
            ->select(['id', 'path'])
            ->lazyById(500)
            ->each(function (Asset $asset) use ($disk, $oldDirectory, $newDirectory): void {
                $path = $asset->path;
                $target = $newDirectory.substr($path, strlen($oldDirectory));

                if (Storage::disk($disk)->exists($path) && ! Storage::disk($disk)->exists($target)) {
                    if (! Storage::disk($disk)->move($path, $target)) {
                        throw new \RuntimeException(trans('dam::app.admin.dam.index.directory.cannot-move'));
                    }
                }
            });
    }

    public function copyDirectoryWithStorage(string $newPath, string $oldPath): void
    {
        $sourcePath = sprintf('%s/%s', Directory::ASSETS_DIRECTORY, $oldPath);
        $disk = Directory::getAssetDisk();
        if (Storage::disk($disk)->exists($sourcePath)) {
        }
    }

    public function getDirectoryTree($id = null)
    {
        $service = resolve(DirectoryPermissionService::class);
        $applyFilter = ! $service->bypass();
        $allowedIds = $applyFilter ? $service->viewableIds() : null;

        $assetRelations = [
            'assets' => fn ($assets) => $applyFilter
                ? $assets->whereIn('dam_asset_directory.directory_id', $service->directlyGrantedIds())
                : $assets,
            'assets.directories',
        ];

        if ($id !== null) {
            if ($applyFilter && ! in_array((int) $id, $allowedIds, true)) {
                return null;
            }

            return $this->model->with([...$assetRelations, 'children' => fn ($children) => $applyFilter
                ? $children->whereIn('id', $allowedIds)
                : $children])
                ->where('id', $id)
                ->first();
        }

        $query = $this->model->with($assetRelations);

        if ($applyFilter) {
            $query->whereIn('id', $allowedIds);
        }

        $rollup = $applyFilter
            ? $this->getAssetCountsRollup($service->directlyGrantedIds())
            : $this->getAssetCountsRollup();

        return $query->get()
            ->each(fn (Directory $dir): int => $dir->assets_total_count = (int) ($rollup[$dir->id] ?? 0))
            ->toTree();
    }

    public function getDirectoryTreeOnly()
    {
        $service = resolve(DirectoryPermissionService::class);

        $rootQuery = $this->model->withCount('children')->whereNull('parent_id');

        if (! $service->bypass()) {
            $rootQuery->whereIn('id', $service->viewableIds());
        }

        $roots = $rootQuery->get();

        foreach ($roots as $root) {
            $root->has_children = $root->children_count > 0;

            $page = $this->getShallowChildren($root->id, $service);
            $root->children = $page['data']->all();
            $root->children_has_more = $page['has_more'];
        }

        return $roots;
    }

    public function getShallowChildren(int $parentId, ?DirectoryPermissionService $service = null, int $offset = 0, int $limit = self::DEFAULT_TREE_PAGE_SIZE): array
    {
        $service ??= resolve(DirectoryPermissionService::class);

        $limit = max(1, $limit);
        $offset = max(0, $offset);

        $query = $this->model
            ->withCount('children')
            ->where('parent_id', $parentId)
            ->orderBy('name');

        if (! $service->bypass()) {
            $query->whereIn('id', $service->viewableIds());
        }

        $rows = $query->skip($offset)->take($limit + 1)->get();

        $hasMore = $rows->count() > $limit;

        $children = $rows->take($limit)->map(function ($dir) {
            $dir->has_children = $dir->children_count > 0;
            $dir->children = [];

            return $dir;
        })->values();

        return [
            'data'     => $children,
            'has_more' => $hasMore,
        ];
    }

    public function getAncestorPath(int $id): Collection
    {
        $target = $this->model->select('id', '_lft', '_rgt', 'parent_id', 'name')->find($id);

        if (! $target) {
            return collect();
        }

        return $this->model
            ->withCount('children')
            ->where('_lft', '<=', $target->_lft)
            ->where('_rgt', '>=', $target->_rgt)
            ->orderBy('_lft')
            ->get()
            ->map(function ($dir) {
                $dir->has_children = $dir->children_count > 0;
                $dir->children = [];

                return $dir;
            });
    }

    public function getSubtreeAssetCounts(array $ids, ?array $allowedDescendantIds = null): array
    {
        $ids = array_values(array_unique(array_filter($ids, fn (mixed $id): bool => $id > 0)));

        if ($ids === []) {
            return [];
        }

        if ($allowedDescendantIds === []) {
            return array_fill_keys($ids, 0);
        }

        $prefix = DB::getTablePrefix();
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $descendantFilter = '';
        $bindings = $ids;

        if ($allowedDescendantIds !== null) {
            $dPlaceholders = implode(',', array_fill(0, count($allowedDescendantIds), '?'));
            $descendantFilter = "AND descendant.id IN ({$dPlaceholders})";
            $bindings = array_merge($allowedDescendantIds, $ids);
        }

        $rows = DB::select("
            SELECT ancestor.id AS id, COUNT(DISTINCT ad.asset_id) AS total
            FROM {$prefix}dam_directories AS ancestor
            LEFT JOIN {$prefix}dam_directories AS descendant
                ON descendant._lft >= ancestor._lft AND descendant._rgt <= ancestor._rgt
                {$descendantFilter}
            LEFT JOIN {$prefix}dam_asset_directory AS ad
                ON ad.directory_id = descendant.id
            WHERE ancestor.id IN ({$placeholders})
            GROUP BY ancestor.id
        ", $bindings);

        return collect($rows)
            ->mapWithKeys(fn (object $row): array => [(int) $row->id => (int) $row->total])
            ->all();
    }

    public function getFullDirectoryTreeOnly()
    {
        $rollup = $this->getAssetCountsRollup();

        return $this->model->withCount('assets')
            ->get()
            ->each(fn (Directory $dir): int => $dir->assets_total_count = (int) ($rollup[$dir->id] ?? 0))
            ->toTree();
    }

    public function getAncestorPathsForIds(array $ids): Collection
    {
        $ids = array_values(array_unique(array_filter($ids, fn (mixed $id): bool => (int) $id > 0)));

        if ($ids === []) {
            return collect();
        }

        $prefix = DB::getTablePrefix();
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $rows = DB::select("
            SELECT DISTINCT ancestor.id, ancestor._lft
            FROM {$prefix}dam_directories AS ancestor
            INNER JOIN {$prefix}dam_directories AS descendant
                ON ancestor._lft <= descendant._lft
                AND ancestor._rgt >= descendant._rgt
            WHERE descendant.id IN ({$placeholders})
            ORDER BY ancestor._lft
        ", $ids);

        $ancestorIds = collect($rows)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

        if (empty($ancestorIds)) {
            return collect();
        }

        return $this->model
            ->withCount('children')
            ->whereIn('id', $ancestorIds)
            ->orderBy('_lft')
            ->get()
            ->map(function ($dir) {
                $dir->has_children = $dir->children_count > 0;
                $dir->assets_total_count = 0;
                $dir->children = [];

                return $dir;
            });
    }

    public function getDescendantIds(int $id): array
    {
        $node = $this->model->where('id', $id)->first(['_lft', '_rgt']);

        if (! $node) {
            return [];
        }

        return $this->model
            ->where('_lft', '>', $node->_lft)
            ->where('_rgt', '<', $node->_rgt)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    public function getAssetCountsRollup(?array $allowedDirectoryIds = null): array
    {
        $prefix = DB::getTablePrefix();

        if ($allowedDirectoryIds === []) {
            $rows = DB::select("SELECT id FROM {$prefix}dam_directories");

            return collect($rows)
                ->mapWithKeys(fn (object $row): array => [(int) $row->id => 0])
                ->all();
        }

        $descendantFilter = '';
        $bindings = [];

        if ($allowedDirectoryIds !== null) {
            $placeholders = implode(',', array_fill(0, count($allowedDirectoryIds), '?'));
            $descendantFilter = "AND descendant.id IN ({$placeholders})";
            $bindings = $allowedDirectoryIds;
        }

        $rows = DB::select("
            SELECT ancestor.id AS id, COUNT(DISTINCT ad.asset_id) AS total
            FROM {$prefix}dam_directories AS ancestor
            LEFT JOIN {$prefix}dam_directories AS descendant
                ON descendant._lft >= ancestor._lft
                AND descendant._rgt <= ancestor._rgt
                {$descendantFilter}
            LEFT JOIN {$prefix}dam_asset_directory AS ad
                ON ad.directory_id = descendant.id
            GROUP BY ancestor.id
        ", $bindings);

        return collect($rows)
            ->mapWithKeys(fn (object $row): array => [(int) $row->id => (int) $row->total])
            ->all();
    }

    public function search(string $query, int $limit = 20, int $offset = 0)
    {
        $builder = $this->buildSearchQuery($query);

        if ($builder === null) {
            return collect();
        }

        $matches = $builder
            ->orderBy('name')
            ->orderBy('id')
            ->offset(max(0, $offset))
            ->limit($limit)
            ->get(['id', 'name', 'parent_id', '_lft', '_rgt']);

        return $this->attachAncestorPaths($matches);
    }

    public function searchCount(string $query): int
    {
        $builder = $this->buildSearchQuery($query);

        return $builder === null ? 0 : $builder->count();
    }

    protected function buildSearchQuery(string $query)
    {
        $query = trim($query);

        if (mb_strlen($query) < 2) {
            return null;
        }

        $service = resolve(DirectoryPermissionService::class);

        $builder = $this->model->newQuery()
            ->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($query).'%']);

        if (! $service->bypass()) {
            $builder->whereIn('id', $service->viewableIds());
        }

        return $builder;
    }

    protected function attachAncestorPaths($directories)
    {
        if ($directories->isEmpty()) {
            return $directories->values();
        }

        $table = $this->model->getTable();
        $ids = $directories->pluck('id')->all();

        $rows = DB::table("{$table} as anc")
            ->join("{$table} as child", function (JoinClause $join): void {
                $join->whereColumn('anc._lft', '<=', 'child._lft')
                    ->whereColumn('anc._rgt', '>=', 'child._rgt');
            })
            ->whereIn('child.id', $ids)
            ->orderBy('child.id')
            ->orderBy('anc._lft')
            ->select('anc.id as anc_id', 'anc.name as anc_name', 'child.id as for_id')
            ->get()
            ->groupBy('for_id');

        return $directories->map(function ($directory) use ($rows) {
            $ancestors = $rows->get($directory->id, collect());
            $directory->path_names = $ancestors->pluck('anc_name')->all();
            $directory->path_ids = $ancestors->pluck('anc_id')->all();

            return $directory;
        })->values();
    }

    public function isDirectoryWritable(Directory $directory, string $actionType = 'create', bool $hasParent = true): bool
    {
        $directoryPath = sprintf('%s/%s', Directory::ASSETS_DIRECTORY, $hasParent ? $directory->generatePath() : '');

        if (! $directory->isWritable($directoryPath)) {
            throw new \Exception(trans('dam::app.admin.dam.index.directory.not-writable', [
                'type'       => 'directory',
                'actionType' => $actionType,
                'path'       => $directoryPath,
            ]));
        }

        return true;
    }
}
