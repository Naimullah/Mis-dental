<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureLocalEmailVerification
{
    public function handle(Request $request, Closure $next): Response
    {
        if (app()->environment(['local', 'testing']) && config('auth.local_development.require_email_verification', true) === false) {
            return $next($request);
        }

        return app(EnsureEmailIsVerified::class)->handle($request, $next);
    }
}
