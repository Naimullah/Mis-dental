<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Patients\PatientConsentRequest;
use App\Models\Patients\PatientConsent;
use App\Services\Patients\PatientConsentService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class PatientConsentController extends Controller
{
    public function __construct(private readonly PatientConsentService $service) {}

    public function index(Request $request, int $clinic, int $patient): JsonResponse|Response
    {
        $query = $this->service->visible($request->user(), $clinic, $patient);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:40'],
            'dir' => [Rule::in(['asc', 'desc'])],
            'status' => [Rule::in(['draft', 'given', 'withdrawn', 'voided'])],
            'per_page' => ['integer', Rule::in([10, 25, 50, 100])],
            'page' => ['integer', 'min:1'],
        ]);
        if (isset($filters['status'])) {
            $query->where('consent_status', $filters['status']);
        }

        $term = trim($filters['q'] ?? '');
        if ($term !== '') {
            $like = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereHas('templateVersion', fn ($versions) => $versions->where('clinic_id', $clinic)
                ->where(fn ($matches) => $matches->whereRaw("version_code LIKE ? ESCAPE '!'", [$like])
                    ->orWhereHas('template', fn ($templates) => $templates->where('clinic_id', $clinic)
                        ->whereRaw("consent_code LIKE ? ESCAPE '!'", [$like]))));
        }
        $consents = $query->orderBy('id', $filters['dir'] ?? 'desc')
            ->paginate($filters['per_page'] ?? 25)->appends($filters);
        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($consents);
        }

        $actor = $request->user();
        $context = [PatientConsent::class, $clinic, $patient];
        $create = $actor->can('create', $context);
        $update = $actor->can('update', $context);
        $consents->through(function (PatientConsent $row) use ($actor, $update): array {
            return [
                ...$row->only(['id', 'consent_status', 'signer_name', 'signer_relationship', 'is_guardian', 'given_at', 'withdrawn_at']),
                'code' => $row->templateVersion->template->consent_code,
                'locale_code' => $row->templateVersion->locale_code,
                'version_code' => $row->templateVersion->version_code,
                'editable' => $update && $row->consent_status === 'draft' && $row->captured_by === $actor->id,
            ];
        });

        $reviews = app(\App\Services\Patients\VerifiedPatientPortalIdentity::class);
        $links = [];
        foreach ($reviews->reviewBranches($actor, $clinic, $patient) as $branch) {
            $links[] = ['name' => $branch->name, 'url' => route('portal.patient-reviews.index',
                ['clinic' => $clinic, 'patient' => $patient, 'branch' => $branch->id], false)];
        }

        return Inertia::render('portal/patient-consents/index', [
            'reviewLinks' => $links,
            'base' => route('portal.patient-consents.index', compact('clinic', 'patient'), false),
            'consents' => $consents,
            'filters' => $filters,
            'abilities' => ['create' => $create, 'update' => $update, 'void' => $actor->can('voidConsent', $context)],
            'versions' => $create ? $this->service->choices($actor, $clinic, $patient)->get() : [],
        ]);
    }

    public function wording(Request $request, int $clinic, int $patient, int $consent): JsonResponse
    {
        return response()->json($this->service->wording($request->user(), $clinic, $patient, $consent));
    }

    public function change(PatientConsentRequest $request, int $clinic, int $patient, ?int $consent = null): RedirectResponse
    {
        try {
            $this->service->change($request->user(), $clinic, $patient, $request->operation(), $consent, $request->validated());
        } catch (ModelNotFoundException|HttpException $error) {
            if (! $request->inertia() || ($error instanceof HttpException && $error->getStatusCode() !== 409)) {
                throw $error;
            }
            throw ValidationException::withMessages(['consent' => __('Consent wording could not be verified.')]);
        }

        return to_route('portal.patient-consents.index', compact('clinic', 'patient'), 303);
    }
}
