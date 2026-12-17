<?php

namespace App\Http\Middleware;

use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Permissions\CustomPermissions;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AuditRefusedPermissionWrites
{
    public function handle(Request $request, Closure $next): Response
    {
        $actor = $request->user();
        $denied = $actor instanceof User && $actor->cannot(Permission::MANAGE_DEFINITIONS);
        $response = $next($request);

        if ($denied && ($response->exception ?? null) instanceof AuthorizationException) {
            $permission = $request->route('permission');
            app(CustomPermissions::class)->refused($actor, $permission instanceof Permission ? $permission->id : null, 'unauthorized');
        }

        return $response;
    }
}
