<?php

namespace App\Services\Clinics;

use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\Departments\Department;
use App\Models\Permissions\Permission;
use App\Models\Positions\Position;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class Positions
{
    public function __construct(private readonly AuditTrail $audit) {}

    public function filters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', Rule::in(['active', 'inactive'])],
            'sort' => ['sometimes', Rule::in(['title', 'id', 'is_active'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
        ]) + ['q' => null, 'state' => null, 'sort' => 'title', 'direction' => 'asc'];
    }

    public function paginate(Department $department, array $filters): LengthAwarePaginator
    {
        $query = $department->positions()->select('positions.*')
            ->selectSub(HrNameTranslations::localized('position', app()->getLocale()), 'localized_title');
        if (filled($filters['q'])) {
            $term = '%'.strtr($filters['q'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("LOWER(title) LIKE LOWER(?) ESCAPE '!'", [$term]);
        }
        if ($filters['state'] !== null) {
            $query->where('is_active', $filters['state'] === 'active');
        }

        return $query->orderBy($filters['sort'], $filters['direction'])->orderBy('id', $filters['direction'])
            ->paginate(20)->withQueryString();
    }

    public function save(User $actor, Clinic $clinic, int $departmentId, ?int $id, string $title): void
    {
        $this->write($actor, $clinic, $departmentId, function (Department $department) use ($actor, $id, $title): void {
            $position = $id === null ? new Position : $department->positions()->lockForUpdate()->findOrFail($id);
            if ($id === null) {
                $this->ensureActiveDepartment($department, 'title');
                $position->clinic_id = $department->clinic_id;
                $position->department_id = $department->id;
            } elseif ($position->title === $title) {
                return;
            }

            $key = mb_convert_case($title, MB_CASE_FOLD);
            $taken = $department->positions()->when($id !== null, fn ($q) => $q->where('id', '<>', $id))
                ->pluck('title')->contains(fn (string $other): bool => mb_convert_case($other, MB_CASE_FOLD) === $key);
            if ($taken) {
                throw ValidationException::withMessages(['title' => __('This department already has a position with that title.')]);
            }

            $position->title = $title;
            $this->persist($actor, $position, $id === null ? 'created' : 'renamed');
        });
    }

    public function setActive(User $actor, Clinic $clinic, int $departmentId, int $id, bool $active): void
    {
        $this->write($actor, $clinic, $departmentId, function (Department $department) use ($actor, $id, $active): void {
            $position = $department->positions()->lockForUpdate()->findOrFail($id);
            if ($position->is_active === $active) {
                return;
            }
            if ($active) {
                $this->ensureActiveDepartment($department, 'is_active');
            }
            $position->is_active = $active;
            $this->persist($actor, $position, $active ? 'reactivated' : 'deactivated');
        });
    }

    private function write(User $actor, Clinic $clinic, int $departmentId, callable $operation): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_POSITIONS);
        DB::transaction(function () use ($clinic, $departmentId, $operation): void {
            $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
            if ($clinic->status === ClinicStatus::Closed) {
                throw ValidationException::withMessages(['title' => __('A closed clinic cannot be changed.')]);
            }

            $operation(Department::query()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($departmentId));
        });
    }

    private function ensureActiveDepartment(Department $department, string $field): void
    {
        if (! $department->is_active) {
            throw ValidationException::withMessages([$field => __('Choose an active department.')]);
        }
    }

    private function persist(User $actor, Position $position, string $event): void
    {
        if (! $position->save()) {
            throw new RuntimeException('The position write was cancelled.');
        }
        $this->audit->record('clinic.position_'.$event, 'position', $position->id, $actor, clinicId: $position->clinic_id);
    }
}
