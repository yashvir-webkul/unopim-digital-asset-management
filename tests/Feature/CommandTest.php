<?php

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Webkul\User\Models\Admin;

beforeEach(function () {

    Storage::fake('private');
    Storage::fake('s3');
    DB::shouldReceive('table')->andReturnSelf();
    DB::shouldReceive('count')->andReturn(2);
    DB::shouldReceive('lazyById')->byDefault()->andReturn(collect([
        (object) ['id' => 1, 'path' => 'foo/bar1.jpg'],
        (object) ['id' => 2, 'path' => 'foo/bar2.jpg'],
    ]));
});

it('denies access for invalid credentials', function () {
    $admin = Admin::factory()->create(['email' => 'user@example.com', 'password' => bcrypt('secret')]);
    Hash::shouldReceive('check')->andReturn(false);

    $this->artisan('unopim:dam:move-asset-to-s3')
        ->expectsQuestion('Email address', 'user@example.com')
        ->expectsQuestion('Password', 'wrongpass')
        ->expectsConfirmation(trans('dam::app.s3.new'), 'no')
        ->expectsConfirmation(trans('dam::app.s3.delete'), 'no')
        ->expectsOutput('Invalid credentials.')
        ->assertFailed();
});

it('moves all assets to s3 when valid credentials are provided', function () {
    $admin = Admin::factory()->create(['email' => 'user@example.com', 'password' => bcrypt('secret')]);
    Hash::shouldReceive('check')->andReturn(true);

    Storage::disk('private')->put('foo/bar1.jpg', 'content1');
    Storage::disk('private')->put('foo/bar2.jpg', 'content2');

    $this->artisan('unopim:dam:move-asset-to-s3')
        ->expectsQuestion('Email address', 'user@example.com')
        ->expectsQuestion('Password', 'secret')
        ->expectsConfirmation(trans('dam::app.s3.new'), 'no')
        ->expectsConfirmation(trans('dam::app.s3.delete'), 'no')
        ->expectsOutputToContain('DAM migration complete.')
        ->assertExitCode(0);

    Storage::disk('s3')->assertExists('foo/bar1.jpg');
    Storage::disk('s3')->assertExists('foo/bar2.jpg');
    Storage::disk('private')->assertExists('foo/bar1.jpg');
});

it('deletes local files after moving when delete option is yes', function () {
    $admin = Admin::factory()->create(['email' => 'user@example.com', 'password' => bcrypt('secret')]);
    Hash::shouldReceive('check')->andReturn(true);

    Storage::disk('private')->put('foo/bar1.jpg', 'content1');
    Storage::disk('private')->put('foo/bar2.jpg', 'content2');

    $this->artisan('unopim:dam:move-asset-to-s3')
        ->expectsQuestion('Email address', 'user@example.com')
        ->expectsQuestion('Password', 'secret')
        ->expectsConfirmation(trans('dam::app.s3.new'), 'no')
        ->expectsConfirmation(trans('dam::app.s3.delete'), 'yes')
        ->expectsOutputToContain('Local files deleted.')
        ->expectsOutputToContain('DAM migration complete.')
        ->assertExitCode(0);

    Storage::disk('s3')->assertExists('foo/bar1.jpg');
    Storage::disk('private')->assertMissing('foo/bar1.jpg');
});

it('skips assets already on s3 when migrateNew is yes', function () {
    $admin = Admin::factory()->create(['email' => 'user@example.com', 'password' => bcrypt('secret')]);
    Hash::shouldReceive('check')->andReturn(true);

    Storage::disk('private')->put('foo/bar1.jpg', 'content1');
    Storage::disk('private')->put('foo/bar2.jpg', 'content2');
    Storage::disk('s3')->put('foo/bar1.jpg', 'content1');

    $this->artisan('unopim:dam:move-asset-to-s3')
        ->expectsQuestion('Email address', 'user@example.com')
        ->expectsQuestion('Password', 'secret')
        ->expectsConfirmation(trans('dam::app.s3.new'), 'yes')
        ->expectsConfirmation(trans('dam::app.s3.delete'), 'no')
        ->expectsOutputToContain('DAM migration complete.')
        ->assertExitCode(0);

    Storage::disk('s3')->assertExists('foo/bar1.jpg');
    Storage::disk('s3')->assertExists('foo/bar2.jpg');
});

it('logs missing file paths and continues', function () {
    $admin = Admin::factory()->create(['email' => 'user@example.com', 'password' => bcrypt('secret')]);
    Hash::shouldReceive('check')->andReturn(true);

    Storage::disk('private')->put('foo/bar1.jpg', 'content1');

    $this->artisan('unopim:dam:move-asset-to-s3')
        ->expectsQuestion('Email address', 'user@example.com')
        ->expectsQuestion('Password', 'secret')
        ->expectsConfirmation(trans('dam::app.s3.new'), 'no')
        ->expectsConfirmation(trans('dam::app.s3.delete'), 'no')
        ->expectsOutputToContain('DAM migration complete.')
        ->assertExitCode(0);

    Storage::disk('s3')->assertExists('foo/bar1.jpg');
    Storage::disk('s3')->assertMissing('foo/bar2.jpg');
});

it('retains local files and reports failed S3 uploads', function (string $new, bool $cover) {
    Admin::factory()->create(['email' => 'user@example.com', 'password' => bcrypt('secret')]);
    $local = Storage::disk('private');
    $files = ['foo/bar1.jpg', 'preview/1356/foo/bar1.jpg', 'thumbnails/foo/bar1.jpg', 'cover.jpg'];

    foreach ($files as $file) {
        $local->put($file, 'content');
    }

    DB::shouldReceive('lazyById')->andReturn(collect([
        (object) ['id' => 1, 'path' => 'foo/bar1.jpg', 'meta_data' => ['cover_art_path' => 'cover.jpg']],
    ]));

    $s3 = Mockery::mock(FilesystemAdapter::class);
    $s3->allows('fileExists')->andReturn(false);
    $s3->expects('put')->times($cover ? 2 : 1)->andReturnUsing(fn ($path) => $cover && $path !== 'cover.jpg');
    Storage::set('s3', $s3);

    $this->artisan('unopim:dam:move-asset-to-s3')
        ->expectsQuestion('Email address', 'user@example.com')
        ->expectsQuestion('Password', 'secret')
        ->expectsConfirmation(trans('dam::app.s3.new'), $new)
        ->expectsConfirmation(trans('dam::app.s3.delete'), 'yes')
        ->expectsOutput(trans('dam::app.s3.failed', ['id' => 1]))
        ->assertFailed();

    $local->assertExists($cover ? ['cover.jpg'] : $files);
})->with(['yes', 'no'])->with([true, false]);

it('checks the current S3 object when the cached listing is stale during new-only migration', function () {
    Admin::factory()->create(['email' => 'user@example.com', 'password' => bcrypt('secret')]);
    $path = 'foo/bar1.jpg';
    Storage::disk('private')->put($path, 'older');
    $disk = Storage::disk('s3');
    $disk->put($path, 'newer');
    $connector = Mockery::mock($disk);
    $connector->allows('exists')->andReturnFalse();
    Storage::set('s3', $connector);

    $this->artisan('unopim:dam:move-asset-to-s3')
        ->expectsQuestion('Email address', 'user@example.com')
        ->expectsQuestion('Password', 'secret')
        ->expectsConfirmation(trans('dam::app.s3.new'), 'yes')
        ->expectsConfirmation(trans('dam::app.s3.delete'), 'yes')
        ->assertSuccessful();

    expect($disk->get($path))->toBe('newer')
        ->and(Storage::disk('private')->get($path))->toBe('older');
});
