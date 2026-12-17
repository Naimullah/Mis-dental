<?php

namespace App\Http\Middleware;

use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\RolePermissions\ExpiredRolePermissionRequest;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class AuditRefusedRolePermissionWrites
{
    public function handle(Request $request, Closure $next): Response
    {
        $action = match ($request->route()?->getName()) {
            'platform.security.role-permissions.store' => 'permission.request_refused',
            'platform.security.role-permissions.approve' => 'permission.approval_refused',
            'platform.security.role-permissions.execute' => 'permission.execution_refused',
            default => null,
        };

        $actor = $request->user();
        $response = $next($request);
        $exception = $response->exception ?? null;

        // The routing pipeline renders the refusal after the business transaction has unwound.
        if ($action !== null && (in_array($response->getStatusCode(), [401, 403], true)
            || $exception instanceof AuthenticationException
            || $exception instanceof ValidationException)) {
            $changeId = filter_var($request->route('change'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $trail = app(AuditTrail::class);
            $id = $trail->record(
                $action,
                'role_permission_request',
                $changeId === false ? null : $changeId,
                $actor instanceof User ? $actor : null,
                'failure',
            );
            $reason = match (true) {
                $exception instanceof ExpiredRolePermissionRequest => 'expired',
                in_array($response->getStatusCode(), [401, 403], true) || $exception instanceof AuthenticationException => 'unauthorized',
                default => 'request_rejected',
            };
            if ($exception instanceof ExpiredRolePermissionRequest) {
                $trail->record('permission.request_expired', 'role_permission_request', $changeId === false ? null : $changeId, $actor instanceof User ? $actor : null, 'failure');
            }
            if (Schema::hasTable('audit_log_changes')) {
                $trail->recordChanges($id, ['reason' => [null, $reason]]);
            }
        }

        return $response;
    }
}
