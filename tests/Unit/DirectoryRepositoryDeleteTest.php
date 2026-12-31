<?php

use Illuminate\Support\Facades\Storage;
use Webkul\DAM\Models\Directory;
use Webkul\DAM\Repositories\DirectoryRepository;

it('returns the delete result and removes the directory from storage', function () {
    $disk = Directory::getAssetDisk();
    Storage::fake($disk);

    $root = Directory::factory()->create(['name' => 'DeleteRoot']);
    $directory = Directory::factory()->create(['name' => 'Obsolete', 'parent_id' => $root->id]);

    Storage::disk($disk)->makeDirectory('assets/DeleteRoot/Obsolete');

    $result = app(DirectoryRepository::class)->delete($directory->id);

    expect($result)->toBeTruthy()
        ->and(Directory::find($directory->id))->toBeNull();

    Storage::disk($disk)->assertMissing('assets/DeleteRoot/Obsolete');
});

it('deletes an S3 prefix even when there is no directory marker', function () {
    config(['filesystems.default' => 's3']);
    $disk = Storage::fake('s3');
    $disk->put('assets/Root/Sub/Child/file.jpg', 'remove');
    $disk->put('assets/Root/Sub2/file.jpg', 'keep');

    $connector = Mockery::mock($disk);
    $connector->allows('exists')->andReturnFalse();
    Storage::set('s3', $connector);

    app(DirectoryRepository::class)->deleteDirectoryWithStorage('Root/Sub');

    $disk->assertMissing('assets/Root/Sub/Child/file.jpg');
    expect($disk->get('assets/Root/Sub2/file.jpg'))->toBe('keep');
});

it('does not write an S3 marker over an existing object when creating a directory', function () {
    config(['filesystems.default' => 's3']);
    $disk = Storage::fake('s3');
    $disk->put('assets/Root/Photos', 'existing');
    $connector = Mockery::mock($disk);
    $connector->shouldNotReceive('makeDirectory');
    Storage::set('s3', $connector);

    app(DirectoryRepository::class)->createDirectoryWithStorage('Root/Photos');

    expect($disk->get('assets/Root/Photos'))->toBe('existing');
});
