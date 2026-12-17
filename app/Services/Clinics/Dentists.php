<?php

namespace App\Services\Clinics;

use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\Employees\Employee;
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

/** T05.05 list, register and change dentists. Name and contact details stay on the employee. */
class Dentists
{
    public const STATUSES = ['active', 'suspended', 'inactive'];

    public function __construct(private readonly AuditTrail $audit) {}

    public function filters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(self::STATUSES)],
            'license' => ['nullable', Rule::in(['valid', 'expired'])],
            'country' => ['nullable', 'string', 'size:2'],
            'sort' => ['sometimes', Rule::in(['registration', 'name', 'valid_until'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
        ]) + ['q' => null, 'status' => null, 'license' => null, 'country' => null, 'sort' => 'name', 'direction' => 'asc'];
    }

    /** One clinic's dentists, or every clinic's when none is given. */
    public function paginate(?Clinic $clinic, array $filters): LengthAwarePaginator
    {
        $today = now()->toDateString();
        $query = DB::table('dentists as d')
            ->join('employees as e', 'e.id', '=', 'd.employee_id')
            ->join('clinics as c', 'c.id', '=', 'd.clinic_id')
            ->join('license_types as t', 't.id', '=', 'd.license_type_id')
            ->select('d.id', 'd.clinic_id', 'd.employee_id', 'd.professional_registration_no', 'd.license_country_code',
                'd.license_type_id', 'd.license_valid_until', 'd.professional_status', 'e.employee_no', 'e.first_name', 'e.last_name',
                'c.name as clinic_name', 't.name as license_type_name')
            ->when($clinic !== null, fn ($query) => $query->where('d.clinic_id', $clinic->id));

        if (filled($filters['q'])) {
            $term = '%'.strtr($filters['q'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match
                ->whereRaw("LOWER(d.professional_registration_no) LIKE LOWER(?) ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(e.first_name) LIKE LOWER(?) ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(e.last_name) LIKE LOWER(?) ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(e.employee_no) LIKE LOWER(?) ESCAPE '!'", [$term]));
        }
        if ($filters['status'] !== null) {
            $query->where('d.professional_status', $filters['status']);
        }
        if ($filters['country'] !== null) {
            $query->where('d.license_country_code', $filters['country']);
        }
        match ($filters['license']) {
            'valid' => $query->where(fn ($open) => $open->whereNull('d.license_valid_until')->orWhere('d.license_valid_until', '>=', $today)),
            'expired' => $query->where('d.license_valid_until', '<', $today),
            default => null,
        };
        $column = ['registration' => 'd.professional_registration_no', 'name' => 'e.last_name', 'valid_until' => 'd.license_valid_until'][$filters['sort']];

        return $query->orderBy($column, $filters['direction'])->orderBy('d.id', $filters['direction'])
            ->paginate(20)->withQueryString()
            ->through(fn (object $row): array => [
                ...(array) $row,
                'is_expired' => $row->license_valid_until !== null && substr($row->license_valid_until, 0, 10) < $today,
            ]);
    }

    /** @param array<string, mixed> $input */
    public function save(User $actor, Clinic $clinic, ?int $id, array $input): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_DENTISTS);

        DB::transaction(function () use ($actor, $clinic, $id, $input): void {
            $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
            if ($clinic->status === ClinicStatus::Closed) {
                throw ValidationException::withMessages(['professional_registration_no' => __('A closed clinic cannot be changed.')]);
            }

            $current = $id === null ? null : DB::table('dentists')->where('clinic_id', $clinic->id)->where('id', $id)->lockForUpdate()->first();
            abort_if($id !== null && $current === null, 404);
            $row = [
                'professional_registration_no' => $input['professional_registration_no'],
                'license_country_code' => $input['license_country_code'],
                'license_type_id' => (int) $input['license_type_id'],
                'license_valid_until' => $input['license_valid_until'] ?? null,
                'professional_status' => $input['professional_status'],
            ];

            if ($current === null) {
                $employee = Employee::query()->where('clinic_id', $clinic->id)->lockForUpdate()->find((int) $input['employee_id']);
                if ($employee === null || $employee->status === 'terminated') {
                    throw ValidationException::withMessages(['employee_id' => __('Choose a current employee of this clinic.')]);
                }
                if (DB::table('dentists')->where('employee_id', $employee->id)->exists()) {
                    throw ValidationException::withMessages(['employee_id' => __('This employee already has a dentist record.')]);
                }
            }

            // A newly chosen license type must be an active practitioner type of the license country.
            if ($current === null || (int) $current->license_type_id !== $row['license_type_id']
                || $current->license_country_code !== $row['license_country_code']) {
                $type = DB::table('license_types')->where([
                    'id' => $row['license_type_id'], 'country_code' => $row['license_country_code'],
                    'applies_to' => 'practitioner', 'is_active' => true,
                ])->exists();
                if (! $type) {
                    throw ValidationException::withMessages(['license_type_id' => __('Choose an active practitioner license type of that country.')]);
                }
            }

            $taken = DB::table('dentists')->where('license_country_code', $row['license_country_code'])
                ->whereRaw('LOWER(professional_registration_no) = ?', [mb_strtolower($row['professional_registration_no'])])
                ->when($current !== null, fn ($query) => $query->where('id', '<>', $current->id))->exists();
            if ($taken) {
                throw ValidationException::withMessages(['professional_registration_no' => __('This registration number is already recorded for that country.')]);
            }

            if ($current === null) {
                $dentistId = DB::table('dentists')->insertGetId([...$row, 'clinic_id' => $clinic->id, 'employee_id' => $employee->id]);
                $event = 'registered';
            } else {
                if (collect($row)->every(fn ($value, string $key): bool => (string) $current->{$key} === (string) $value)) {
                    return;
                }
                DB::table('dentists')->where('id', $current->id)->update($row);
                $dentistId = $current->id;
                $event = 'updated';
            }
            if (! $dentistId) {
                throw new RuntimeException('The dentist write was cancelled.');
            }
            $this->audit->record('clinic.dentist_'.$event, 'dentist', $dentistId, $actor, clinicId: $clinic->id);
        });
    }
}
