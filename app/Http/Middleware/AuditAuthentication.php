<?php

namespace App\Http\Middleware;

use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class AuditAuthentication
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs(
            'two-factor.enable', 'two-factor.confirm', 'two-factor.disable',
            'two-factor.regenerate-recovery-codes', 'passkey.store', 'passkey.destroy', 'verification.verify',
            'two-factor.login.store', 'passkey.login',
        )) {
            // These controllers dispatch their security event after writing. Keep both writes atomic.
            DB::beginTransaction();
            try {
                if ($request->routeIs('two-factor.login.store')) {
                    $this->guardChallenge($request);
                }
                $response = $next($request);
            } catch (Throwable $exception) {
                DB::rollBack();
                throw $exception;
            }
            // The routing pipeline can render a database exception before returning here.
            if ($response->isServerError()) {
                DB::rollBack();
            } else {
                DB::commit();
            }
        } else {
            $response = $next($request);
        }

        $throttled = $response->getStatusCode() === 429;
        $failedPasskey = $request->routeIs('passkey.login')
            && ($response->isClientError() || ($response->exception ?? null) instanceof ValidationException);
        if ($request->routeIs('login.store', 'two-factor.login.store', 'passkey.login') && ($throttled || $failedPasskey)) {
            app(AuditTrail::class)->record('auth.login', 'user', result: 'failure', source: 'auth');
        }
        if ($request->routeIs('logout') && $response->isRedirection()) {
            Inertia::clearHistory();
        }
        if ($request->routeIs('two-factor.qr-code', 'two-factor.secret-key', 'two-factor.recovery-codes')) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }

    private function guardChallenge(Request $request): void
    {
        $id = $request->session()->get('login.id');
        if (! is_int($id) && ! is_string($id)) {
            $request->session()->forget(['login.id', 'login.remember']);

            return;
        }

        $query = User::query()->whereKey($id)->where('is_active', true);
        // Fortify resolves the challenged user directly by ID. Hold the account through verification.
        $active = DB::getDriverName() === 'sqlite'
            ? $query->toBase()->update(['is_active' => DB::raw('is_active')]) === 1
            : $query->lockForUpdate()->first(['id']) !== null;
        if (! $active) {
            $request->session()->forget(['login.id', 'login.remember']);
            app(AuditTrail::class)->record('auth.mfa', 'user', result: 'failure', source: 'auth');
        }

    }
}
