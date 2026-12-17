<?php

namespace App\Services\Clinics;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * T05.08 dentist branch assignments. They rest on the employee's own active assignment at the
 * branch and grant no system access.
 */
class DentistAssignments
{
    public const STATUSES = ['active', 'ended', 'cancelled'];

    public function __construct(private readonly AuditTrail $audit) {}

    public function filters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(self::STATUSES)],
            'branch' => ['nullable', 'integer'],
            'sort' => ['sometimes', Rule::in(['starts_on', 'ends_on', 'status'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
        ]) + ['q' => null, 'status' => null, 'branch' => null, 'sort' => 'starts_on', 'direction' => 'desc'];
    }

    public function paginate(?int $dentistId, array $filters): LengthAwarePaginator
    {
        $query = DB::table('dentist_branch_assignments as a')
            ->join('dentists as d', 'd.id', '=', 'a.dentist_id')
            ->join('employees as e', 'e.id', '=', 'd.employee_id')
            ->join('clinics as c', 'c.id', '=', 'a.clinic_id')
            ->join('clinic_branches as b', 'b.id', '=', 'a.branch_id')
            ->select('a.id', 'a.clinic_id', 'a.dentist_id', 'a.branch_id', 'a.starts_on', 'a.ends_on', 'a.status',
                'e.first_name', 'e.last_name', 'd.professional_registration_no', 'c.name as clinic_name', 'b.name as branch_name')
            ->when($dentistId !== null, fn ($query) => $query->where('a.dentist_id', $dentistId));

        if (filled($filters['q'])) {
            $term = '%'.strtr($filters['q'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match
                ->whereRaw("LOWER(e.first_name) LIKE LOWER(?) ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(e.last_name) LIKE LOWER(?) ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(d.professional_registration_no) LIKE LOWER(?) ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(b.name) LIKE LOWER(?) ESCAPE '!'", [$term]));
        }
        if ($filters['status'] !== null) {
            $query->where('a.status', $filters['status']);
        }
        if ($filters['branch'] !== null) {
            $query->where('a.branch_id', $filters['branch']);
        }

        return $query->orderBy('a.'.$filters['sort'], $filters['direction'])->orderBy('a.id', $filters['direction'])
            ->paginate(20)->withQueryString();
    }

    /** @param array<string, mixed> $input */
    public function create(User $actor, Clinic $clinic, int $dentistId, array $input): void
    {
        $this->write($actor, $clinic, $dentistId, function (Clinic $clinic, object $dentist) use ($actor, $input): void {
            $row = [
                'clinic_id' => $clinic->id,
                'dentist_id' => $dentist->id,
                'branch_id' => (int) $input['branch_id'],
                'starts_on' => $input['starts_on'],
                'ends_on' => $input['ends_on'] ?? null,
                'status' => 'active',
            ];
            $this->ensureOpen($clinic, $row['branch_id']);
            $this->ensureEligible($dentist);
            $this->ensureFits($dentist, $row, null);
            $this->record('created', $actor, DB::table('dentist_branch_assignments')->insertGetId($row), $clinic);
        });
    }

    /** Only the end date of an active assignment can change. */
    public function update(User $actor, Clinic $clinic, int $dentistId, int $id, ?string $endsOn): void
    {
        $this->write($actor, $clinic, $dentistId, function (Clinic $clinic, object $dentist) use ($actor, $id, $endsOn): void {
            $current = $this->locked($dentist, $id);
            $this->ensureOpen($clinic, (int) $current->branch_id);
            // Extending needs the same eligibility as a new assignment.
            if ($current->ends_on !== null && ($endsOn === null || $endsOn > $current->ends_on)) {
                $this->ensureEligible($dentist);
            }
            $this->ensureFits($dentist, [...(array) $current, 'ends_on' => $endsOn], $id);
            DB::table('dentist_branch_assignments')->where('id', $id)->update(['ends_on' => $endsOn]);
            $this->record('updated', $actor, $id, $clinic);
        });
    }

    /** Ending and cancelling only take work away, so they also work for closed clinics and branches. */
    public function end(User $actor, Clinic $clinic, int $dentistId, int $id, string $date): void
    {
        $this->write($actor, $clinic, $dentistId, function (Clinic $clinic, object $dentist) use ($actor, $id, $date): void {
            $current = $this->locked($dentist, $id);
            if ($date < $current->starts_on || ($current->ends_on !== null && $date > $current->ends_on)) {
                throw ValidationException::withMessages(['ends_on' => __('The end must fall within the assignment.')]);
            }
            DB::table('dentist_branch_assignments')->where('id', $id)->update(['ends_on' => $date, 'status' => 'ended']);
            $this->record('ended', $actor, $id, $clinic);
        });
    }

    public function cancel(User $actor, Clinic $clinic, int $dentistId, int $id): void
    {
        $this->write($actor, $clinic, $dentistId, function (Clinic $clinic, object $dentist) use ($actor, $id): void {
            $this->locked($dentist, $id);
            DB::table('dentist_branch_assignments')->where('id', $id)->update(['status' => 'cancelled']);
            $this->record('cancelled', $actor, $id, $clinic);
        });
    }

    private function write(User $actor, Clinic $clinic, int $dentistId, callable $operation): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_DENTIST_ASSIGNMENTS);

        DB::transaction(function () use ($clinic, $dentistId, $operation): void {
            $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
            $dentist = DB::table('dentists')->where('clinic_id', $clinic->id)->where('id', $dentistId)->lockForUpdate()->first();
            abort_if($dentist === null, 404);
            $operation($clinic, $dentist);
        });
    }

    private function locked(object $dentist, int $id): object
    {
        $row = DB::table('dentist_branch_assignments')->where('dentist_id', $dentist->id)->where('id', $id)->lockForUpdate()->first();
        abort_if($row === null, 404);
        if ($row->status !== 'active') {
            throw ValidationException::withMessages(['status' => __('This assignment is history and cannot be changed.')]);
        }

        return $row;
    }

    private function ensureOpen(Clinic $clinic, int $branchId): void
    {
        $branch = $clinic->branches()->lockForUpdate()->find($branchId);
        if ($branch === null) {
            throw ValidationException::withMessages(['branch_id' => __('Choose a branch of this clinic.')]);
        }
        if ($clinic->status === ClinicStatus::Closed || $branch->status === BranchStatus::Closed) {
            throw ValidationException::withMessages(['branch_id' => __('A closed clinic or branch cannot be changed.')]);
        }
    }

    private function ensureEligible(object $dentist): void
    {
        $expired = $dentist->license_valid_until !== null && substr($dentist->license_valid_until, 0, 10) < now()->toDateString();
        if ($dentist->professional_status !== 'active' || $expired) {
            throw ValidationException::withMessages(['branch_id' => __('The dentist must be active with an unexpired license.')]);
        }
    }

    /** @param array<string, mixed> $row */
    private function ensureFits(object $dentist, array $row, ?int $except): void
    {
        if ($row['ends_on'] !== null && $row['ends_on'] < $row['starts_on']) {
            throw ValidationException::withMessages(['ends_on' => __('The end must not be before the start.')]);
        }

        // The employee must hold an active assignment at this branch for the whole period.
        $covered = DB::table('employee_branch_assignments')
            ->where(['employee_id' => $dentist->employee_id, 'branch_id' => $row['branch_id'], 'status' => 'active'])
            ->where('starts_on', '<=', $row['starts_on'])
            ->where(function ($query) use ($row): void {
                $query->whereNull('ends_on');
                if ($row['ends_on'] !== null) {
                    $query->orWhere('ends_on', '>=', $row['ends_on']);
                }
            })->exists();
        if (! $covered) {
            throw ValidationException::withMessages(['branch_id' => __('The employee needs an active assignment at this branch covering the period.')]);
        }

        $overlaps = DB::table('dentist_branch_assignments')
            ->where(['dentist_id' => $dentist->id, 'branch_id' => $row['branch_id']])->where('status', '<>', 'cancelled')
            ->when($except !== null, fn ($query) => $query->where('id', '<>', $except))
            ->where(fn ($query) => $query->whereNull('ends_on')->orWhere('ends_on', '>=', $row['starts_on']))
            ->when($row['ends_on'] !== null, fn ($query) => $query->where('starts_on', '<=', $row['ends_on']))
            ->exists();
        if ($overlaps) {
            throw ValidationException::withMessages(['starts_on' => __('This dentist is already assigned to this branch in that period.')]);
        }
    }

    private function record(string $event, User $actor, int $id, Clinic $clinic): void
    {
        $this->audit->record('clinic.dentist_assignment_'.$event, 'dentist_assignment', $id, $actor, clinicId: $clinic->id);
    }
}
