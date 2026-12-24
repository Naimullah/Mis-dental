<?php

namespace App\Services\Clinics;

use App\Models\Clinics\Clinic;
use App\Models\Employees\EmployeeSalaryStructure;
use App\Models\Users\User;
use App\Policies\EmployeeSalaryStructurePolicy;
use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PDOException;
use SensitiveParameter;

final class EmployeeSalaryStructures
{
    public function __construct(
        private readonly EmployeeSalaryStructurePolicy $policy,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function listing(User $actor, Clinic $clinic, array $filters): array
    {
        $can = $this->policy->abilities($actor, $clinic);
        abort_unless($can['view'], 403);

        $table = 'employee_salary_structures';
        $query = EmployeeSalaryStructure::query()->where("$table.clinic_id", $clinic->id)
            ->join('employees as e', function ($join) use ($table): void {
                $join->on('e.id', '=', "$table.employee_id")->on('e.clinic_id', '=', "$table.clinic_id");
            });
        if ($filters['archived']) {
            $query->onlyTrashed();
        }
        if (filled($filters['q'])) {
            $term = '%'.strtr(mb_strtolower(trim($filters['q'])), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(lower(e.employee_no) LIKE ? ESCAPE '!' OR lower(e.first_name || ' ' || e.last_name) LIKE ? ESCAPE '!')", [$term, $term]);
        }
        if ($filters['currency']) {
            $query->where('currency_code', $filters['currency']);
        }
        if ($filters['on']) {
            $query->where('effective_from', '<=', $filters['on'])
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $filters['on']));
        }
        $columns = ["$table.id", "$table.clinic_id", 'employee_id', 'e.employee_no', 'e.first_name', 'e.last_name',
            'currency_code', 'effective_from', 'effective_to', 'approved_by', "$table.deleted_at"];
        if ($can['view_sensitive']) {
            array_push($columns, 'base_salary', 'fixed_allowance');
        }
        $rows = $query->orderBy($filters['sort'], $filters['direction'])->orderByDesc("$table.id")
            ->paginate(20, $columns)->appends($filters)
            ->through(function (EmployeeSalaryStructure $row) use ($can): array {
                $data = $row->only(['id', 'employee_id', 'employee_no', 'first_name', 'last_name', 'currency_code', 'effective_from', 'effective_to']);
                $data['approved'] = $row->approved_by !== null;
                if ($can['view_sensitive']) {
                    $data += $row->only(['base_salary', 'fixed_allowance']);
                    $data['revision'] = $row->revision();
                }

                return $data;
            });
        $employees = $can['create'] && ! $filters['archived']
            ? DB::table('employees')->where('clinic_id', $clinic->id)->orderBy('employee_no')
                ->get(['id', 'employee_no', 'first_name', 'last_name']) : [];
        $currencies = DB::table('currencies')->orderBy('code')->get(['code', 'minor_units', 'is_active']);

        return compact('can', 'rows', 'employees', 'currencies');
    }

    /** @param array<string, mixed> $data */
    public function write(User $actor, Clinic $clinic, string $action, ?int $id, #[SensitiveParameter] array $data): void
    {
        abort_unless(in_array($action, ['create', 'update', 'approve', 'delete', 'restore'], true), 403);
        $this->policy->authorize($actor, $clinic, $action);
        try {
            DB::transaction(function () use ($actor, $clinic, $action, $id, $data): void {
                $existing = EmployeeSalaryStructure::query()->withTrashed()->where('clinic_id', $clinic->id);
                $employeeId = $action === 'create' ? $data['employee_id']
                    : (clone $existing)->whereKey($id)->value('employee_id');
                abort_if($employeeId === null, 404);

                // Serialize changes to every period for this employee, including the first one.
                $employee = DB::table('employees')->where('clinic_id', $clinic->id)
                    ->where('id', $employeeId)->lockForUpdate()->first(['id', 'employee_no']);
                if (! $employee) {
                    throw ValidationException::withMessages(['employee_id' => __('Choose an employee of this clinic.')]);
                }
                $this->policy->authorize($actor, $clinic, $action);

                if ($action === 'create') {
                    $row = new EmployeeSalaryStructure;
                    $row->clinic_id = $clinic->id;
                    $row->employee_id = $employee->id;
                } else {
                    $row = $existing->where('employee_id', $employee->id)->lockForUpdate()->findOrFail($id);
                    if ($row->trashed() !== ($action === 'restore') || ! hash_equals($row->revision(), $data['revision'] ?? '')) {
                        throw ValidationException::withMessages(['revision' => __('This salary record changed. Reload the page.')]);
                    }
                }

                if ($action === 'delete') {
                    // There are no inbound foreign keys. Keep the row and its audit history.
                    if (in_array($row->id, config('employee_salaries.held_ids'), true)
                        || in_array($employee->employee_no, config('employee_salaries.protected_employee_numbers'), true)) {
                        throw ValidationException::withMessages(['revision' => __('This salary record is protected.')]);
                    }
                    $saved = $row->delete();
                } else {
                    $this->checkPeriodAndPay($row, $data, $action);
                    if ($action === 'approve') {
                        if ($row->approved_by !== null) {
                            throw ValidationException::withMessages(['revision' => __('This salary record is already approved.')]);
                        }
                        $row->approved_by = $actor->id;
                        $saved = $row->save();
                    } elseif ($action === 'restore') {
                        $row->approved_by = null;
                        $saved = $row->restore();
                    } else {
                        if ($action === 'update' && ! $row->isDirty()) {
                            return;
                        }
                        $this->persistPay($row);
                        $saved = true;
                    }
                }
                if (! $saved) {
                    throw ValidationException::withMessages(['revision' => __('The salary change could not be saved.')]);
                }
                $this->audit->record('clinic.salary_'.$action, 'employee_salary_structure', $row->id, $actor, clinicId: $clinic->id);
            });
        } catch (PDOException $error) {
            // Database messages and bindings can contain compensation. Never propagate them.
            if ($error->getCode() === '23P01' || str_contains($error->getMessage(), 'Salary periods overlap')) {
                $this->overlap();
            }
            throw ValidationException::withMessages(['revision' => __('The salary change could not be saved.')]);
        }
    }

    /** @param array<string, mixed> $data */
    private function checkPeriodAndPay(EmployeeSalaryStructure $row, #[SensitiveParameter] array $data, string $action): void
    {
        $editing = in_array($action, ['create', 'update'], true);
        if ($editing) {
            $row->effective_from = $data['effective_from'];
            $row->effective_to = $data['effective_to'] ?? null;
            $row->currency_code = $data['currency_code'];
        }
        if ($row->effective_to !== null && $row->effective_to < $row->effective_from) {
            throw ValidationException::withMessages(['effective_to' => __('The end date must be on or after the start date.')]);
        }

        $minor = DB::table('currencies')->where('code', $row->currency_code)->where('is_active', true)
            ->sharedLock()->value('minor_units');
        if (! is_int($minor) || $minor < 0 || $minor > 4) {
            throw ValidationException::withMessages(['currency_code' => __('Choose an active currency with up to four decimal places.')]);
        }
        foreach (['base_salary', 'fixed_allowance'] as $field) {
            $raw = (string) ($editing ? $data[$field] : $row->$field);
            if (! preg_match('/\A[0-9]{1,15}(?:\.[0-9]{1,12})?\z/', $raw)) {
                throw ValidationException::withMessages([$field => __('Enter a nonnegative amount up to 15 whole digits and 12 decimal places.')]);
            }
            $amount = BigDecimal::of($raw)->toScale($minor, RoundingMode::HalfUp)->toScale(4);
            if ($amount->isGreaterThanOrEqualTo('1000000000000000') || (! $editing && ! $amount->isEqualTo($raw))) {
                throw ValidationException::withMessages([$field => __('Check the amount and currency precision.')]);
            }
            if ($editing) {
                $row->$field = (string) $amount;
            }
        }

        $others = EmployeeSalaryStructure::query()->where(['clinic_id' => $row->clinic_id, 'employee_id' => $row->employee_id]);
        if ($row->exists) {
            $others->whereKeyNot($row->id);
        }
        if ($row->effective_to !== null) {
            $others->where('effective_from', '<=', $row->effective_to);
        }
        if ($others->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $row->effective_from))->exists()) {
            $this->overlap();
        }
    }

    private function overlap(): never
    {
        throw ValidationException::withMessages(['effective_from' => __('This employee already has a salary period covering these dates.')]);
    }

    private function persistPay(#[SensitiveParameter] EmployeeSalaryStructure $row): void
    {
        // Use the transaction's PDO connection so Laravel query events never carry salary bindings.
        $pdo = DB::connection()->getPdo();
        $values = [$row->base_salary, $row->fixed_allowance, $row->currency_code, $row->effective_from, $row->effective_to, $row->clinic_id, $row->employee_id];
        if ($row->exists) {
            $statement = $pdo->prepare('UPDATE employee_salary_structures SET base_salary=?, fixed_allowance=?, currency_code=?,
                effective_from=?, effective_to=?, approved_by=NULL WHERE clinic_id=? AND employee_id=? AND id=? AND deleted_at IS NULL RETURNING id');
            $values[] = $row->id;
        } else {
            $statement = $pdo->prepare('INSERT INTO employee_salary_structures
                (base_salary, fixed_allowance, currency_code, effective_from, effective_to, clinic_id, employee_id)
                VALUES (?, ?, ?, ?, ?, ?, ?) RETURNING id');
        }
        $statement->execute($values);
        $id = $statement->fetchColumn();
        $statement->closeCursor();
        if (! $id) {
            throw ValidationException::withMessages(['revision' => __('The salary change could not be saved.')]);
        }
        $row->id = (int) $id;
        if (DB::getDriverName() === 'sqlite') {
            // NUMERIC affinity can silently lose significant digits. Refuse lossy writes.
            $stored = EmployeeSalaryStructure::query()->where('clinic_id', $row->clinic_id)->findOrFail($row->id);
            foreach (['base_salary', 'fixed_allowance'] as $field) {
                if ($row->$field !== $stored->$field) {
                    throw ValidationException::withMessages([$field => __('Check the amount and currency precision.')]);
                }
            }
        }
    }
}
