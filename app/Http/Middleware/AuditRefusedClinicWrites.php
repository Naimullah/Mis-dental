<?php

namespace App\Http\Middleware;

use App\Models\Clinics\Clinic;
use App\Services\Audit\AuditTrail;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * P05.01: a signed-in user's refused clinic write (403 or failed validation) is recorded,
 * without any submitted values. Runs outside the write's transaction, so the record is kept.
 */
class AuditRefusedClinicWrites
{
    private const ACTIONS = ['store', 'update', 'activate', 'suspend', 'reactivate', 'close'];

    public function __construct(private readonly AuditTrail $audit) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $name = (string) $request->route()?->getName();
        $action = str_replace('platform.tenants.clinics.', '', $name);
        $refused = $response->getStatusCode() === 403
            || ($response->exception ?? null) instanceof ValidationException;

        if (str_starts_with($name, 'platform.tenants.clinics.') && in_array($action, self::ACTIONS, true)
            && $refused && $request->user() !== null) {
            $parameter = $request->route('clinic');
            $id = $parameter instanceof Clinic ? $parameter->id : Clinic::query()->whereKey($parameter)->value('id');
            $this->audit->record('clinic.'.($action === 'store' ? 'create' : $action).'_refused', 'clinic', $id,
                $request->user(), 'failure', clinicId: $id);
        }

        return $response;
    }
}
