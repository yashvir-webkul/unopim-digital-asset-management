<?php

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Webkul\Core\Tree;
use Webkul\User\Bouncer;
use Webkul\User\Http\Middleware\Bouncer as BouncerMiddleware;

it('restricts DAM actions to their assigned roles', function (string $route, string $permission): void {
    $endpoint = Route::getRoutes()->getByName($route);
    expect($endpoint)->not->toBeNull();

    // Keep the real route middleware, but avoid executing the controller action.
    $endpoint->setAction(['uses' => static fn () => response()->noContent()] + $endpoint->getAction());
    $parameters = array_fill_keys($endpoint->parameterNames(), 1);

    if (isset($parameters['type'])) {
        $parameters['type'] = $permission === 'dam.directory.share' ? 'directory' : 'asset';
    }

    $url = route($route, $parameters);
    $method = $endpoint->methods()[0];

    $this->loginWithPermissions('custom', ['dashboard']);
    $this->json($method, $url)->assertForbidden();

    $this->loginWithPermissions('custom', [$permission]);
    $this->json($method, $url)->assertNoContent();
})->with([
    ['admin.dam.directory.children', 'dam.directory.index'],
    ['admin.dam.directory.paths', 'dam.directory.index'],
    ['admin.dam.assets.mass_ai_tag', 'dam.asset.update'],
    ['admin.dam.configuration.ai-tagging.models', 'dam.configuration.ai_tagging_platforms'],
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

it('classifies every DAM admin route for the installed Bouncer', function (): void {
    $acl = resolve('acl');
    $routes = collect(Route::getRoutes()->getRoutesByName())
        ->filter(fn (RoutingRoute $route): bool => $route->named('admin.dam.*')
            && in_array(BouncerMiddleware::class, app('router')->gatherRouteMiddleware($route), true))
        ->keys();

    $mapped = $acl->roles;

    if (method_exists(Bouncer::class, 'canAccessRoute')) {
        $mapped += $acl->alternateRoles + config('route_access', []);
    }

    expect($routes)->not->toBeEmpty()
        ->and($routes->diff(array_keys($mapped))->values()->all())->toBe([]);
});

it('only promotes missing DAM permissions on legacy middleware', function (): void {
    $tree = Tree::create();
    $tree->roles = ['admin.dam.existing' => 'dam.asset.edit'];
    $tree->alternateRoles = ['admin.dam.example' => ['dam.asset.view']];

    config(['route_access' => [
        'admin.dam.example'   => ['dam.asset.view', 'dam.asset_assign'],
        'admin.dam.existing'  => ['dam.asset.update'],
        'admin.other.example' => ['dashboard'],
    ]]);

    $this->app->bind('acl', static fn () => $tree);
    $acl = resolve('acl');

    expect($acl->roles['admin.dam.existing'])->toBe('dam.asset.edit')
        ->and($acl->roles)->not->toHaveKey('admin.other.example')
        ->and($acl->alternateRoles)->not->toHaveKey('admin.dam.existing');

    if (method_exists(Bouncer::class, 'canAccessRoute')) {
        expect($acl->roles)->not->toHaveKey('admin.dam.example')
            ->and($acl->alternateRoles['admin.dam.example'])->toBe(['dam.asset.view']);

        return;
    }

    expect($acl->roles['admin.dam.example'])->toBe('dam.asset.view')
        ->and($acl->alternateRoles['admin.dam.example'])->toBe(['dam.asset_assign']);
});
