<?php

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Webkul\DAM\Jobs\CopyDirectory;
use Webkul\DAM\Jobs\CopyDirectoryStructure;
use Webkul\DAM\Jobs\DeleteDirectory;
use Webkul\DAM\Jobs\MassCopy;
use Webkul\DAM\Jobs\MassMove;
use Webkul\DAM\Jobs\MoveDirectoryStructure;
use Webkul\DAM\Models\ActionRequest;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Models\Directory;
use Webkul\DAM\Repositories\DirectoryRepository;

beforeEach(function () {
    $this->loginAsAdmin();
});

function createPendingActionRequest(string $eventType): void
{
    ActionRequest::create([
        'event_type' => $eventType,
        'status'     => 'pending',
        'admin_id'   => auth()->id(),
    ]);
}

it('dispatches delete directory job', function () {
    Bus::fake();

    $directory = Directory::factory()->create();

    DeleteDirectory::dispatch($directory->id, auth()->id());

    Bus::assertDispatched(DeleteDirectory::class);
});

it('delete directory job is queueable', function () {
    Queue::fake();

    $directory = Directory::factory()->create();

    DeleteDirectory::dispatch($directory->id, auth()->id());

    Queue::assertPushed(DeleteDirectory::class);
});

it('delete directory job deletes directory and its assets', function () {
    $disk = Directory::getAssetDisk();
    Storage::fake($disk);

    $parent = Directory::factory()->create(['name' => 'Parent']);
    $directory = Directory::factory()->create(['name' => 'ToDelete', 'parent_id' => $parent->id]);

    $asset = Asset::factory()->create([
        'file_name' => 'test.jpg',
        'path'      => 'assets/Parent/ToDelete/test.jpg',
    ]);
    $directory->assets()->attach($asset->id);

    Storage::disk($disk)->put('assets/Parent/ToDelete/test.jpg', 'content');
    Storage::disk($disk)->makeDirectory('assets/Parent/ToDelete');

    $directoryId = $directory->id;

    createPendingActionRequest('delete_directory');

    $job = new DeleteDirectory($directoryId, auth()->id());
    $job->handle();

    $this->assertDatabaseMissing('dam_directories', ['id' => $directoryId]);
});

it('dispatches copy directory structure job', function () {
    Bus::fake();

    $directory = Directory::factory()->create();

    CopyDirectoryStructure::dispatch($directory->id, auth()->id());

    Bus::assertDispatched(CopyDirectoryStructure::class);
});

it('copy directory structure job is queueable', function () {
    Queue::fake();

    $directory = Directory::factory()->create();

    CopyDirectoryStructure::dispatch($directory->id, auth()->id());

    Queue::assertPushed(CopyDirectoryStructure::class);
});

it('copy directory structure creates a new directory with copy suffix', function () {
    $disk = Directory::getAssetDisk();
    Storage::fake($disk);

    $parent = Directory::factory()->create(['name' => 'Root']);
    $directory = Directory::factory()->create(['name' => 'Original', 'parent_id' => $parent->id]);

    Storage::disk($disk)->makeDirectory('assets/Root/Original');

    createPendingActionRequest('copy_directory_structure');

    $job = new CopyDirectoryStructure($directory->id, auth()->id());
    $job->handle();

    $this->assertDatabaseHas('dam_directories', [
        'name'      => 'Original 1th copy',
        'parent_id' => $parent->id,
    ]);
});

it('dispatches move directory structure job', function () {
    Bus::fake();

    $source = Directory::factory()->create();
    $target = Directory::factory()->create();

    MoveDirectoryStructure::dispatch($source->id, $target->id, auth()->id());

    Bus::assertDispatched(MoveDirectoryStructure::class);
});

it('move directory structure job changes parent', function () {
    $disk = Directory::getAssetDisk();
    Storage::fake($disk);

    $root = Directory::factory()->create(['name' => 'Root']);
    $source = Directory::factory()->create(['name' => 'Source', 'parent_id' => $root->id]);
    $target = Directory::factory()->create(['name' => 'Target', 'parent_id' => $root->id]);

    Storage::disk($disk)->makeDirectory('assets/Root/Source');
    Storage::disk($disk)->makeDirectory('assets/Root/Target');

    createPendingActionRequest('move_directory_structure');

    $job = new MoveDirectoryStructure($source->id, $target->id, auth()->id());
    $job->handle();

    $source->refresh();
    expect($source->parent_id)->toBe($target->id);
});

it('move directory structure job updates asset paths', function () {
    $disk = Directory::getAssetDisk();
    Storage::fake($disk);

    $root = Directory::factory()->create(['name' => 'Root']);
    $source = Directory::factory()->create(['name' => 'Source', 'parent_id' => $root->id]);
    $target = Directory::factory()->create(['name' => 'Target', 'parent_id' => $root->id]);

    $asset = Asset::factory()->create([
        'file_name' => 'file.jpg',
        'path'      => 'assets/Root/Source/file.jpg',
    ]);
    $source->assets()->attach($asset->id);

    Storage::disk($disk)->makeDirectory('assets/Root/Source');
    Storage::disk($disk)->makeDirectory('assets/Root/Target');
    Storage::disk($disk)->put('assets/Root/Source/file.jpg', 'content');

    createPendingActionRequest('move_directory_structure');

    $job = new MoveDirectoryStructure($source->id, $target->id, auth()->id());
    $job->handle();

    $asset->refresh();
    expect($asset->path)->toContain('Target');
});

it('move directory structure job rewrites asset paths in nested subdirectories', function () {
    $disk = Directory::getAssetDisk();
    Storage::fake($disk);

    $root = Directory::factory()->create(['name' => 'Root']);
    $source = Directory::factory()->create(['name' => 'Source', 'parent_id' => $root->id]);
    $child = Directory::factory()->create(['name' => 'Child', 'parent_id' => $source->id]);
    $target = Directory::factory()->create(['name' => 'Target', 'parent_id' => $root->id]);

    $asset = Asset::factory()->create([
        'file_name' => 'nested.jpg',
        'path'      => 'assets/Root/Source/Child/nested.jpg',
    ]);
    $child->assets()->attach($asset->id);

    Storage::disk($disk)->put('assets/Root/Source/Child/nested.jpg', 'content');
    Storage::disk($disk)->makeDirectory('assets/Root/Target');

    createPendingActionRequest('move_directory_structure');

    (new MoveDirectoryStructure($source->id, $target->id, auth()->id()))->handle();

    expect($asset->refresh()->path)->toBe('assets/Root/Target/Source/Child/nested.jpg');
});

it('mass move job rewrites asset paths in nested subdirectories', function () {
    $disk = Directory::getAssetDisk();
    Storage::fake($disk);

    $root = Directory::factory()->create(['name' => 'Root']);
    $source = Directory::factory()->create(['name' => 'Source', 'parent_id' => $root->id]);
    $child = Directory::factory()->create(['name' => 'Child', 'parent_id' => $source->id]);
    $target = Directory::factory()->create(['name' => 'Target', 'parent_id' => $root->id]);

    $asset = Asset::factory()->create([
        'file_name' => 'nested.jpg',
        'path'      => 'assets/Root/Source/Child/nested.jpg',
    ]);
    $child->assets()->attach($asset->id);

    Storage::disk($disk)->put('assets/Root/Source/Child/nested.jpg', 'content');
    Storage::disk($disk)->makeDirectory('assets/Root/Target');

    createPendingActionRequest('mass_move');

    (new MassMove([], [$source->id], $target->id, auth()->id()))->handle();

    expect($asset->refresh()->path)->toBe('assets/Root/Target/Source/Child/nested.jpg')
        ->and(ActionRequest::where('event_type', 'mass_move')->value('status'))->toBe('completed');
});

it('keeps missing assets in their original directory and reports transfer failures', function (string $operation) {
    Storage::fake(Directory::getAssetDisk());
    $root = Directory::factory()->create();
    $source = Directory::factory()->create(['parent_id' => $root->id]);
    $target = Directory::factory()->create(['parent_id' => $root->id]);
    $asset = Asset::factory()->create();
    $source->assets()->attach($asset->id);
    $original = $asset->path;
    $count = Asset::count();
    $event = $operation === 'mass_copy_directory' ? 'mass_copy' : $operation;
    createPendingActionRequest($event);

    $job = match ($operation) {
        'mass_move'           => new MassMove([$asset->id], [], $target->id, auth()->id()),
        'mass_copy'           => new MassCopy([$asset->id], [], $target->id, auth()->id()),
        'mass_copy_directory' => new MassCopy([], [$source->id], $target->id, auth()->id()),
        'copy_directory'      => new CopyDirectory($source->id, $target->id, auth()->id()),
    };
    $job->handle();

    expect(Asset::count())->toBe($count)
        ->and($asset->refresh()->path)->toBe($original)
        ->and($asset->directories->modelKeys())->toBe([$source->id]);

    $this->assertDatabaseHas('dam_action_request', [
        'event_type' => $event,
        'admin_id'   => auth()->id(),
        'status'     => 'failed',
    ]);
})->with(['mass_move', 'mass_copy', 'mass_copy_directory', 'copy_directory']);

it('copies directory assets across chunk boundaries and preserves duplicate filenames', function () {
    $disk = Storage::fake(Directory::getAssetDisk());
    $root = Directory::factory()->create();
    $source = Directory::factory()->create(['parent_id' => $root->id, 'name' => 'Source']);
    $target = Directory::factory()->create(['parent_id' => $root->id, 'name' => 'Target']);
    $rows = [];

    foreach (range(1, 501) as $id) {
        $path = 'batch/'.$id.'.jpg';
        $disk->put($path, (string) $id);
        $rows[] = [
            'file_name' => ($id === 501 ? 1 : $id).'.jpg',
            'path'      => $path,
            'extension' => 'jpg',
            'file_type' => 'image',
            'mime_type' => 'image/jpeg',
            'file_size' => 3,
        ];
    }

    Asset::insert($rows);
    $source->assets()->attach(Asset::whereIn('path', array_column($rows, 'path'))->pluck('id'));
    createPendingActionRequest('copy_directory');

    (new CopyDirectory($source->id, $target->id, auth()->id()))->handle();

    $copy = $target->children()->firstOrFail();
    expect($copy->assets()->count())->toBe(501)
        ->and($disk->get('assets/'.$copy->generatePath().'/1.jpg'))->toBe('1')
        ->and($disk->get('assets/'.$copy->generatePath().'/1 (copy).jpg'))->toBe('501');
});

it('only transfers successful assets in a mixed batch', function (string $operation) {
    $disk = Storage::fake(Directory::getAssetDisk());
    $source = Directory::factory()->create();
    $target = Directory::factory()->create();
    $valid = Asset::factory()->create();
    $missing = Asset::factory()->create();
    $source->assets()->attach([$valid->id, $missing->id]);
    $disk->put($valid->path, 'content');
    createPendingActionRequest($operation);

    $job = $operation === 'mass_move' ? MassMove::class : MassCopy::class;
    (new $job([$valid->id, $missing->id], [], $target->id, auth()->id()))->handle();

    $result = $target->assets()->sole();
    expect($disk->get($result->path))->toBe('content')
        ->and($result->file_name)->toBe($valid->file_name)
        ->and($source->assets()->whereKey($missing->id)->exists())->toBeTrue()
        ->and($valid->id === $result->id)->toBe($operation === 'mass_move');

    $this->assertDatabaseHas('dam_action_request', [
        'event_type' => $operation,
        'admin_id'   => auth()->id(),
        'status'     => 'failed',
    ]);
})->with(['mass_move', 'mass_copy']);

it('keeps the S3 source directory and asset paths when a directory transfer fails', function () {
    config(['filesystems.default' => 's3']);
    $disk = Storage::fake('s3');
    $root = Directory::factory()->create();
    $source = Directory::factory()->create(['parent_id' => $root->id, 'name' => 'Source']);
    $target = Directory::factory()->create(['parent_id' => $root->id, 'name' => 'Target']);
    $path = 'assets/'.$source->generatePath().'/test.jpg';
    $asset = Asset::factory()->create(['path' => $path]);
    $source->assets()->attach($asset->id);
    $disk->put($path, 'content');
    $storage = Mockery::mock($disk);
    $storage->expects('copy')->once()->andReturnFalse();
    $storage->shouldNotReceive('deleteDirectory');
    Storage::set('s3', $storage);
    createPendingActionRequest('mass_move');

    (new MassMove([], [$source->id], $target->id, auth()->id()))->handle();

    expect($source->refresh()->parent_id)->toBe($root->id)
        ->and($asset->refresh()->path)->toBe($path)
        ->and($disk->get($path))->toBe('content');

    $this->assertDatabaseHas('dam_action_request', [
        'event_type' => 'mass_move',
        'admin_id'   => auth()->id(),
        'status'     => 'failed',
    ]);
});

it('copies S3 objects before removing the old directory on a successful move', function () {
    config(['filesystems.default' => 's3']);
    $disk = Storage::fake('s3');
    $root = Directory::factory()->create();
    $source = Directory::factory()->create(['parent_id' => $root->id, 'name' => 'Source']);
    $target = Directory::factory()->create(['parent_id' => $root->id, 'name' => 'Target']);
    $path = 'assets/'.$source->generatePath().'/test.jpg';
    $asset = Asset::factory()->create(['path' => $path]);
    $source->assets()->attach($asset->id);
    $disk->put($path, 'content');
    createPendingActionRequest('mass_move');

    (new MassMove([], [$source->id], $target->id, auth()->id()))->handle();

    $newPath = 'assets/'.$target->generatePath().'/Source/test.jpg';
    expect($source->refresh()->parent_id)->toBe($target->id)
        ->and($asset->refresh()->path)->toBe($newPath)
        ->and($disk->get($newPath))->toBe('content');
    $disk->assertMissing($path);
});

it('keeps objects added to the old S3 prefix after the copy finished', function () {
    config(['filesystems.default' => 's3']);
    $disk = Storage::fake('s3');
    $disk->put('assets/Old/one.png', 'first');

    DB::transaction(function () use ($disk): void {
        resolve(DirectoryRepository::class)->createDirectoryWithStorage('New', 'Old');
        $disk->put('assets/Old/late.png', 'second');
    });

    $disk->assertMissing('assets/Old/one.png');
    expect($disk->get('assets/New/one.png'))->toBe('first')
        ->and($disk->get('assets/Old/late.png'))->toBe('second');
});

it('removes only files written by a directory copy when a missing source causes rollback', function () {
    $disk = Storage::fake(Directory::getAssetDisk());
    $root = Directory::factory()->create();
    $source = Directory::factory()->create(['parent_id' => $root->id, 'name' => 'Source']);
    $target = Directory::factory()->create(['parent_id' => $root->id, 'name' => 'Target']);
    $original = 'assets/'.$source->generatePath().'/one.png';
    $destination = 'assets/'.$target->generatePath().'/Source';
    $valid = Asset::factory()->create(['file_name' => 'one.png', 'path' => $original]);
    $missing = Asset::factory()->create();
    $source->assets()->attach([$valid->id, $missing->id]);
    $disk->put($original, 'first');
    $disk->put($destination.'/unrelated.png', 'untouched');
    createPendingActionRequest('copy_directory');

    (new CopyDirectory($source->id, $target->id, auth()->id()))->handle();

    $disk->assertMissing($destination.'/one.png');
    expect($disk->get($original))->toBe('first')
        ->and($disk->get($destination.'/unrelated.png'))->toBe('untouched')
        ->and($target->children()->exists())->toBeFalse();
    $this->assertDatabaseMissing('dam_assets', ['path' => $destination.'/one.png']);
    $this->assertDatabaseHas('dam_action_request', [
        'event_type' => 'copy_directory',
        'admin_id'   => auth()->id(),
        'status'     => 'failed',
    ]);
});

it('copies selected directories in request order with a single subtree count query', function (): void {
    $disk = Storage::fake(Directory::getAssetDisk());
    $root = Directory::factory()->create();
    $first = Directory::factory()->create(['parent_id' => $root->id, 'name' => 'First']);
    $second = Directory::factory()->create(['parent_id' => $root->id, 'name' => 'Second']);
    $target = Directory::factory()->create(['parent_id' => $root->id, 'name' => 'Target']);
    $asset = Asset::factory()->create(['file_name' => 'photo.jpg']);
    $second->assets()->attach($asset->id);
    $disk->put($asset->path, 'photo');
    createPendingActionRequest('mass_copy');

    $repository = $this->partialMock(DirectoryRepository::class);
    $repository->expects('getSubtreeAssetCounts')->once()
        ->with(Mockery::on(fn (array $ids): bool => count($ids) === 2 && ! array_diff([$first->id, $second->id], $ids)))
        ->andReturn([$first->id => 0, $second->id => 1]);

    (new MassCopy([], [$second->id, $first->id], $target->id, auth()->id()))->handle();

    expect($target->children()->orderBy('id')->pluck('name')->all())->toBe(['Second', 'First'])
        ->and($disk->get('assets/'.$target->generatePath().'/Second/photo.jpg'))->toBe('photo');
});
