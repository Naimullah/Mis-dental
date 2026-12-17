<?php

namespace App\Http\Middleware;

use App\Models\Roles\Role;
use App\Models\Users\User;
use App\Services\Roles\RoleWriteAudit;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AuditRefusedRoleWrites
{
    public function handle(Request $request, Closure $next): Response
    {
        $actor = $request->user();
        $response = $next($request);

        // The service records its own refusals. Here the route gate denied access before the service ran.
        if ($actor instanceof User && ($response->exception ?? null) instanceof AuthorizationException) {
            $role = $request->route('role');
            $id = $role instanceof Role
                ? $role->getKey()
                : filter_var($role, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            app(RoleWriteAudit::class)->refused($actor, $id === false ? null : $id, 'unauthorized');
        }

        return $response;
    }
}
