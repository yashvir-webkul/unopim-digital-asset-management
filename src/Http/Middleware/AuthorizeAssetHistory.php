<?php

namespace Webkul\DAM\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Services\DirectoryPermissionService;

class AuthorizeAssetHistory
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->route('entity') !== 'asset') {
            return $next($request);
        }

        // UnoPim 3.1.5 does not check entity permissions on history routes.
        abort_unless(bouncer()->hasPermission('dam.asset.edit') && bouncer()->hasPermission('history.view'), 403);

        $asset = Asset::findOrFail($request->route('id'));

        abort_unless(resolve(DirectoryPermissionService::class)->canAccessAsset($asset), 403);

        return $next($request);
    }
}
