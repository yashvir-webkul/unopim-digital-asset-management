<?php

use Illuminate\Support\Facades\DB;
use Webkul\AdminApi\Models\Apikey;
use Webkul\DAM\Models\Directory;
use Webkul\DAM\Repositories\DirectoryApiKeyPermissionRepository;
use Webkul\DAM\Services\DirectoryPermissionService;
use Webkul\User\Models\Admin;

beforeEach(function () {
    $this->loginAsAdmin();

    $this->repository = app(DirectoryApiKeyPermissionRepository::class);
    $this->parent = Directory::create(['name' => 'FormParent', 'parent_id' => null]);
    $this->child = Directory::create(['name' => 'FormChild', 'parent_id' => $this->parent->id]);

    $this->apiKey = Apikey::factory()->create([
        'admin_id'        => Admin::factory()->create()->id,
        'permission_type' => 'all',
    ]);

    $this->save = fn (array $data) => $this->put(route('admin.configuration.integrations.update', $this->apiKey->id), [
        'name' => 'Key', 'permission_type' => 'all', ...$data,
    ])->assertRedirect()->assertSessionHasNoErrors();
});

it('shows the directory panel with all directories checked by default', function () {
    foreach ([
        route('admin.configuration.integrations.create'),
        route('admin.configuration.integrations.edit', $this->apiKey->id),
    ] as $url) {
        $html = $this->get($url)->assertOk()
            ->assertSee('dam-directory-permissions-tab', false)
            ->assertSee(trans('dam::app.admin.permissions.api-key-subtitle'))
            ->getContent();

        expect($html)->toMatch('/name="dam_all_directories"[^>]*\schecked/');
    }
});

it('saves the chosen directories when a key is updated', function () {
    ($this->save)(['dam_directory_grants_managed' => 1, 'directories' => [$this->child->id, 99999999]]);

    expect($this->repository->getGrantedIds($this->apiKey->id))->toBe([$this->child->id])
        ->and($this->repository->getSettings($this->apiKey->id)['all_directories'])->toBeFalse();

    $this->get(route('admin.configuration.integrations.edit', $this->apiKey->id))
        ->assertSee('data-explicit-grants="['.$this->child->id.']"', false);
});

it('saves the chosen directories when a key is created', function () {
    $this->post(route('admin.configuration.integrations.store'), [
        'name' => 'New key', 'permission_type' => 'all', 'dam_directory_grants_managed' => 1, 'directories' => [$this->child->id],
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect($this->repository->getGrantedIds(Apikey::latest('id')->first()->id))->toBe([$this->child->id]);
});

it('stores only the topmost directories when sub-directories are inherited', function () {
    ($this->save)(['dam_directory_grants_managed' => 1, 'dam_inherit_children' => 1, 'directories' => [$this->parent->id, $this->child->id]]);

    expect($this->repository->getGrantedIds($this->apiKey->id))->toBe([$this->parent->id]);
});

it('leaves the directories alone when the panel was not submitted', function () {
    $this->repository->sync($this->apiKey->id, false, false, [$this->child->id]);

    ($this->save)([]);

    expect($this->repository->getGrantedIds($this->apiKey->id))->toBe([$this->child->id]);
});

it('keeps hidden grants when a restricted integration editor saves the visible selection', function (): void {
    $this->apiKey->update(['permission_type' => 'custom', 'permissions' => []]);
    $hidden = Directory::factory()->create(['parent_id' => $this->parent->id]);
    $this->repository->sync($this->apiKey->id, false, false, [$this->child->id, $hidden->id]);
    $admin = $this->loginWithPermissions('custom', ['configuration.integrations.edit', 'dam.directory', 'dam.directory.index']);
    DB::table('dam_directory_role')->insert(['role_id' => $admin->role_id, 'directory_id' => $this->child->id]);
    app(DirectoryPermissionService::class)->flush();

    $edit = route('admin.configuration.integrations.edit', $this->apiKey->id);
    $this->get($edit)->assertOk()->assertSee('dam-directory-permissions-tab', false);

    $this->getJson(route('admin.dam.directory.children', $this->parent->id))
        ->assertOk()->assertJsonFragment(['id' => $this->child->id])->assertJsonMissing(['id' => $hidden->id]);

    $this->postJson(route('admin.dam.directory.paths'), ['ids' => [$this->child->id, $hidden->id]])
        ->assertOk()->assertJsonFragment(['id' => $this->child->id])->assertJsonMissing(['id' => $hidden->id]);

    ($this->save)(['permission_type' => 'custom', 'dam_directory_grants_managed' => 1, 'directories' => [$this->child->id]]);

    $this->loginAsAdmin();
    $grants = $this->repository->getGrantedIds($this->apiKey->id);
    $this->get($edit)->assertOk()->assertSee('data-explicit-grants="'.json_encode($grants).'"', false);

    expect($grants)->toEqualCanonicalizing([$this->child->id, $hidden->id]);
});
