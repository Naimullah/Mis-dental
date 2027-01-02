<?php

namespace App\Services\Patients;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission as P;
use App\Services\Access\BranchMembershipAccess;
use Illuminate\Http\Request;

final class PatientNavigation
{
    // Every section also requires patient view on the same effective membership.
    private const SECTIONS = [
        'register' => ['Register patient', P::CREATE_PATIENTS],
        'reviews' => ['Duplicate reviews', P::VIEW_SENSITIVE_PATIENT_DATA, P::VIEW_PATIENT_DUPLICATE_REVIEWS],
        'addresses' => ['Address history', P::VIEW_SENSITIVE_PATIENT_DATA, P::VIEW_PATIENT_ADDRESSES],
        'documents' => ['Identity documents', P::VIEW_SENSITIVE_PATIENT_DATA, P::VIEW_PATIENT_DOCUMENTS],
        'methods' => ['Contact methods', P::VIEW_SENSITIVE_PATIENT_DATA],
        'contacts' => ['Patient contacts', P::VIEW_SENSITIVE_PATIENT_DATA],
        'conditions' => ['Condition history', P::VIEW_SENSITIVE_PATIENT_DATA, P::VIEW_PATIENT_MEDICAL_CONDITIONS],
        'allergies' => ['Allergies', P::VIEW_PATIENT_ALLERGIES],
        'medications' => ['Medications', P::VIEW_SENSITIVE_PATIENT_DATA, P::VIEW_PATIENT_MEDICATIONS],
        'requests' => ['Branch requests', P::VIEW_PATIENT_BRANCH_REQUESTS],
    ];

    public function __construct(private BranchMembershipAccess $access) {}

    private function branches(Request $request): array
    {
        $actor = $request->user();
        if (! $actor || $actor->scope !== 'clinic' || ! $actor->is_active) {
            return [];
        }

        $branches = ClinicBranch::query()->whereHas('memberships', fn ($q) => $q
            ->where('user_id', $actor->id)->where('status', 'active'))->orderBy('name')->orderBy('id')->get();
        $available = [];
        foreach ($branches as $branch) {
            $grants = $this->access->permissions($actor, $branch);
            if (in_array(P::VIEW_PATIENTS, $grants, true)) {
                $available[$branch->id] = [$branch, $grants];
            }
        }

        return $available;
    }

    private function allowed(string $key, array $grants): bool
    {
        return isset(self::SECTIONS[$key]) && ! array_diff([P::VIEW_PATIENTS, ...array_slice(self::SECTIONS[$key], 1)], $grants);
    }

    public function section(Request $request, array $grants): ?string
    {
        $key = $request->query('section');
        if ($key === null) {
            return null;
        }
        abort_unless(is_string($key) && $key !== 'register' && $this->allowed($key, $grants), 403);

        return $key;
    }

    public static function title(?string $key): string
    {
        return self::SECTIONS[$key][0] ?? 'Patients';
    }

    private function url(ClinicBranch $branch, ?string $key, ?int $patient = null): string
    {
        $params = [$branch->clinic_id, $branch->id];
        if ($key === 'register') {
            return route('clinic.patients.create', $params, false);
        }
        if ($key === 'requests') {
            return route('clinic.patient-branch-requests.index', $params, false);
        }
        if (! $patient && $key === 'addresses') {
            return route('clinic.patients.addresses.index', $params, false);
        }
        if ($patient && $key === 'medications') {
            return route('clinic.patients.patient-medications.index', [...$params, $patient], false);
        }
        if ($patient && $key !== 'reviews') {
            return route('clinic.patients.show', [...$params, $patient, 'section' => $key], false);
        }

        return route('clinic.patients.index', [...$params, 'section' => $key, 'pending_reviews' => $key === 'reviews' ? 1 : null], false);
    }

    public function picker(Request $request): array
    {
        $key = $request->query('section');
        abort_unless($key === null || is_string($key), 404);
        $choices = [];
        foreach ($this->branches($request) as [$branch, $grants]) {
            if ($key === null || $this->allowed($key, $grants)) {
                $choices[] = ['id' => $branch->id, 'name' => $branch->name, 'url' => $this->url($branch, $key)];
            }
        }
        abort_if(! $choices, 403);

        return ['branches' => $choices, 'sectionTitle' => self::title($key)];
    }

    public function sidebar(Request $request): ?array
    {
        $available = $this->branches($request);
        if (! $available) {
            return null;
        }
        $branch = $request->route('branch');
        $branchId = $branch instanceof ClinicBranch ? $branch->id : (is_numeric($branch) ? (int) $branch : null);
        $current = $available[$branchId] ?? null;
        $patient = $request->routeIs('clinic.patients.show', 'clinic.patients.patient-medications.index')
            ? (int) $request->route('patient') : null;
        $links = [];
        foreach (self::SECTIONS as $key => [$title]) {
            foreach ($current ? [$current] : $available as [$office, $grants]) {
                if ($this->allowed($key, $grants)) {
                    $links[$key] = [
                        'title' => $title,
                        'url' => $current ? $this->url($office, $key, $patient)
                            : route('clinic.patients.branches', ['section' => $key], false),
                    ];
                    break;
                }
            }
        }
        $active = match (true) {
            $request->routeIs('clinic.patients.create') => 'register',
            $request->routeIs('clinic.patients.addresses.index') => 'addresses',
            $request->routeIs('clinic.patient-branch-requests.*') => 'requests',
            $request->routeIs('clinic.patients.patient-medications.index') => 'medications',
            $request->routeIs('clinic.patients.index') && $request->boolean('pending_reviews') => 'reviews',
            $request->routeIs('clinic.patients.*') => $request->query('section', 'patients'),
            default => null,
        };

        return ['links' => $links, 'active' => $active];
    }
}
