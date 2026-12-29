<?php

use Illuminate\Support\Facades\Route;

it('restricts DAM actions to their assigned roles', function (string $route, string $permission): void {
    expect(Route::has($route))->toBeTrue();

    $this->loginWithPermissions('custom', ['dashboard']);

    expect(bouncer()->canAccessRoute($route))->toBeFalse();

    $this->loginWithPermissions('custom', [$permission]);

    expect(bouncer()->canAccessRoute($route))->toBeTrue();
})->with([
    ['admin.dam.assets.upload.tracker', 'dam.asset.upload'],
    ['admin.dam.assets.image_edit.resize', 'dam.asset.edit'],
    ['admin.dam.explorer.mass_copy', 'dam.directory.store'],
    ['admin.dam.explorer.mass_copy', 'dam.asset.upload'],
    ['admin.dam.explorer.mass_move', 'dam.asset.moved'],
    ['admin.dam.explorer.mass_move', 'dam.directory.moved'],
    ['admin.dam.directory.mass_destroy', 'dam.directory.destroy'],
    ['admin.dam.tags.mass_delete', 'dam.tags.delete'],
    ['admin.dam.shared-links.store', 'dam.asset.share'],
    ['admin.dam.shared-links.store', 'dam.directory.share'],
    ['admin.dam.shared-links.active_for_target', 'dam.asset.share'],
    ['admin.dam.shared-links.active_for_target', 'dam.directory.share'],
    ['admin.dam.shared-links.reauthorize', 'dam.shares.revoke'],
    ['admin.dam.file.preview', 'dam.asset_assign'],
    ['admin.dam.data_transfer.export_filters.tags', 'data_transfer.export'],
]);
