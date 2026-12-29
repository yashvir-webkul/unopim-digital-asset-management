<?php

use Illuminate\Support\Facades\DB;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Models\Directory;

it('loads asset history for a full access admin', function (): void {
    $this->loginAsAdmin();
    $asset = Asset::factory()->create();

    $this->getJson(route('admin.history.index', ['asset', $asset->id]), ['X-Requested-With' => 'XMLHttpRequest'])
        ->assertOk()->assertJsonStructure(['records']);
});

it('limits history and version details to assets the editor can access', function (): void {
    $admin = $this->loginWithPermissions('custom', ['history', 'history.view', 'dam.asset.edit']);
    $directory = Directory::factory()->create();
    DB::table('dam_directory_role')->insert(['role_id' => $admin->role_id, 'directory_id' => $directory->id]);

    $allowed = Asset::factory()->create();
    $allowed->directories()->attach($directory->id);
    $hidden = Asset::factory()->create();
    $hidden->directories()->attach(Directory::factory()->create()->id);

    foreach ([$allowed->id => 200, $hidden->id => 403] as $id => $status) {
        $this->getJson(route('admin.history.index', ['asset', $id]), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertStatus($status);
        $this->getJson(route('admin.history.version.view', ['asset', $id, 1]))->assertStatus($status);
    }
});

it('requires both asset edit and history view permissions', function (array $permissions): void {
    $admin = $this->loginWithPermissions('custom', $permissions);
    DB::table('dam_role_settings')->updateOrInsert(['role_id' => $admin->role_id], ['all_directories' => true]);
    $asset = Asset::factory()->create();

    $this->getJson(route('admin.history.index', ['asset', $asset->id]), ['X-Requested-With' => 'XMLHttpRequest'])
        ->assertForbidden();
})->with([
    'without asset edit'   => [['history', 'history.view']],
    'without history view' => [['history', 'dam.asset.edit']],
]);
