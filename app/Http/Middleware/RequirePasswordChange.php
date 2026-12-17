<?php

namespace App\Http\Middleware;

use App\Models\Users\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequirePasswordChange
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->password_change_required || $request->routeIs(
            'security.edit',
            'user-password.update',
            'password.confirm',
            'password.confirm.store',
            'password.confirmation',
            'logout',
            'verification.notice',
            'verification.verify',
            'verification.send',
        )) {
            return $next($request);
        }

        return redirect()->route('security.edit');
    }
}
