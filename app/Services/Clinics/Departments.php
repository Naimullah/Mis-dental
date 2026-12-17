<?php

namespace App\Services\Clinics;

use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\Departments\Department;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** T05.01 list, create, rename, deactivate and reactivate departments. The clinic row is locked for writes. */
class Departments
{
    public function __construct(private readonly AuditTrail $audit) {}

    public function filters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', Rule::in(['active', 'inactive'])],
            'sort' => ['sometimes', Rule::in(['name', 'id'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
        ]) + ['q' => null, 'state' => null, 'sort' => 'name', 'direction' => 'asc'];
    }

    /** One clinic's departments, or every clinic's (with the clinic name, also searched) when none is given. */
    public function paginate(?Clinic $clinic, array $filters): LengthAwarePaginator
    {
        $query = Department::query()
            ->join('clinics', 'clinics.id', '=', 'departments.clinic_id')
            ->select('departments.id', 'departments.name', 'departments.is_active', 'departments.clinic_id', 'clinics.name as clinic_name')
            ->selectSub(HrNameTranslations::localized('department', app()->getLocale()), 'localized_name')
            ->when($clinic !== null, fn ($query) => $query->where('departments.clinic_id', $clinic->id));
        if (filled($filters['q'])) {
            $term = '%'.strtr($filters['q'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function ($match) use ($clinic, $term): void {
                $match->whereRaw("LOWER(departments.name) LIKE LOWER(?) ESCAPE '!'", [$term]);
                if ($clinic === null) {
                    $match->orWhereRaw("LOWER(clinics.name) LIKE LOWER(?) ESCAPE '!'", [$term]);
                }
            });
        }
        if ($filters['state'] !== null) {
            $query->where('is_active', $filters['state'] === 'active');
        }

        return $query->orderBy('departments.'.$filters['sort'], $filters['direction'])->orderBy('departments.id', $filters['direction'])
            ->paginate(20)->withQueryString();
    }

    public function create(User $actor, Clinic $clinic, string $name): Department
    {
        return $this->write($actor, $clinic, function (Clinic $clinic) use ($actor, $name): Department {
            $this->ensureNameFree($clinic, $name, null);
            $department = new Department(['name' => $name]);
            $department->clinic_id = $clinic->id;
            $this->persist($actor, $department, 'created');

            return $department;
        });
    }

    public function rename(User $actor, Clinic $clinic, int $id, string $name): void
    {
        $this->write($actor, $clinic, function (Clinic $clinic) use ($actor, $id, $name): void {
            $department = $this->locked($clinic, $id);
            if ($department->name === $name) {
                return;
            }
            $this->ensureNameFree($clinic, $name, $department->id);
            $department->name = $name;
            $this->persist($actor, $department, 'renamed');
        });
    }

    public function setActive(User $actor, Clinic $clinic, int $id, bool $active): void
    {
        $this->write($actor, $clinic, function (Clinic $clinic) use ($actor, $id, $active): void {
            $department = $this->locked($clinic, $id);
            if ($department->is_active !== $active) {
                if (! $active && $department->positions()->where('is_active', true)->exists()) {
                    throw ValidationException::withMessages(['is_active' => __('Deactivate the department positions first.')]);
                }
                $department->is_active = $active;
                $this->persist($actor, $department, $active ? 'reactivated' : 'deactivated');
            }
        });
    }

    private function write(User $actor, Clinic $clinic, callable $operation): mixed
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_DEPARTMENTS);

        return DB::transaction(function () use ($clinic, $operation): mixed {
            $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
            if ($clinic->status === ClinicStatus::Closed) {
                throw ValidationException::withMessages(['name' => __('A closed clinic cannot be changed.')]);
            }

            return $operation($clinic);
        });
    }

    private function locked(Clinic $clinic, int $id): Department
    {
        return Department::query()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
    }

    /** Compared in PHP so that letter case is ignored in every alphabet, not only ASCII. */
    private function ensureNameFree(Clinic $clinic, string $name, ?int $except): void
    {
        $wanted = mb_convert_case($name, MB_CASE_FOLD);
        $taken = Department::query()->where('clinic_id', $clinic->id)
            ->when($except !== null, fn ($query) => $query->where('id', '<>', $except))
            ->pluck('name')
            ->contains(fn (string $other): bool => mb_convert_case($other, MB_CASE_FOLD) === $wanted);
        if ($taken) {
            throw ValidationException::withMessages(['name' => __('This clinic already has a department with that name.')]);
        }
    }

    private function persist(User $actor, Department $department, string $event): void
    {
        if (! $department->save()) {
            throw new RuntimeException('The department write was cancelled.');
        }

        $this->audit->record('clinic.department_'.$event, 'department', $department->id, $actor, clinicId: $department->clinic_id);
    }
}
