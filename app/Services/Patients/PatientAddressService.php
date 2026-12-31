<?php

namespace App\Services\Patients;

use App\Enums\PatientStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\PatientAddress;
use App\Models\Users\User;
use App\Policies\PatientAddressPolicy;
use App\Policies\PatientBranchAccessPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use stdClass;

/**
 * Patient addresses with history, always limited to the signed-in branch's clinic and to the patients that branch may
 * see. Saving ends the address of the same type that is in use and adds a new version. Audit rows carry ids only.
 */
final class PatientAddressService
{
    private const COLUMNS = ['a.id', 'a.address_type', 'a.country_code', 'a.city_or_locality', 'a.neighborhood',
        'a.street_address', 'a.landmark', 'a.postal_code', 'a.valid_from', 'a.valid_to', 'area.canonical_name as area'];

    public function __construct(
        private readonly PatientAddressPolicy $policy,
        private readonly PatientBranchAccessPolicy $patients,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * The caller has already checked the view ability and that the branch may see this patient.
     *
     * @return Collection<int, stdClass>
     */
    public function history(ClinicBranch $branch, int $patient): Collection
    {
        return $this->rows($branch)->where('a.patient_id', $patient)->orderByDesc('a.id')->get(self::COLUMNS);
    }

    /**
     * @param  array<string, mixed>  $filters  Validated by the controller.
     * @return LengthAwarePaginator<int, stdClass>
     */
    public function listing(User $actor, ClinicBranch $branch, array $filters): LengthAwarePaginator
    {
        abort_unless($this->policy->viewAny($actor, $branch), 403);
        $query = $this->visibleRows($branch);

        $search = PatientService::searchName(trim($filters['q'] ?? ''));
        if ($search !== '') {
            $like = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $fold = 'lower';
            $connection = DB::connection();
            if ($connection instanceof SQLiteConnection) {
                $connection->getReadPdo()->sqliteCreateFunction(
                    'patient_search_name',
                    fn (?string $value): ?string => $value === null ? null : PatientService::searchName($value),
                    1,
                );
                $fold = 'patient_search_name';
            }
            // Street text is deliberately not searched.
            $query->where(fn ($where) => $where->whereRaw("lower(p.patient_no) LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("{$fold}(a.city_or_locality) LIKE ? ESCAPE '!'", [$like]));
        }
        if (isset($filters['type'])) {
            $query->where('a.address_type', $filters['type']);
        }
        if (isset($filters['state'])) {
            $filters['state'] === 'ended' ? $query->whereNotNull('a.valid_to') : $query->whereNull('a.valid_to');
        }
        if (isset($filters['area'])) {
            $query->where('a.administrative_area_id', $filters['area']);
        }
        $sort = ['valid_from' => 'a.valid_from', 'city_or_locality' => 'a.city_or_locality', 'patient_no' => 'p.patient_no'];

        return $query->orderBy($sort[$filters['sort'] ?? 'valid_from'], $filters['dir'] ?? 'desc')->orderByDesc('a.id')
            ->paginate(20, [...self::COLUMNS, 'a.patient_id', 'p.patient_no'])->appends($filters);
    }

    /**
     * Areas that occur in the addresses this branch may see, for the list filter.
     *
     * @return Collection<int, stdClass>
     */
    public function usedAreas(ClinicBranch $branch): Collection
    {
        return $this->visibleRows($branch)->distinct()->orderBy('a.country_code')->orderBy('area.canonical_name')
            ->get(['area.id', 'a.country_code', 'area.canonical_name as name']);
    }

    /** @param  array<string, mixed>  $data  Validated by PatientAddressRequest. */
    public function save(User $actor, ClinicBranch $branch, int $patient, array $data): void
    {
        $this->write($actor, $branch, $patient, function (ClinicBranch $branch, array $key) use ($actor, $data): void {
            $area = DB::table('administrative_areas')->where('id', $data['administrative_area_id'])->where('is_active', true)->first();
            if (! $area) {
                $this->invalid();
            }
            $current = PatientAddress::query()->where($key)->whereNull('valid_to')->where('address_type', $data['address_type']);
            $old = (clone $current)->lockForUpdate()->value('id');
            $now = now()->utc();
            if ($old !== null) {
                $current->update(['valid_to' => $now]);
                $this->record('patient_address.ended', $old, $actor, $branch, $key['patient_id']);
            }
            $address = PatientAddress::query()->forceCreate($key + [
                'country_code' => $area->country_code, 'valid_from' => $now, 'created_at' => $now,
            ] + $data);
            $this->record('patient_address.created', $address->getKey(), $actor, $branch, $key['patient_id']);
        });
    }

    public function end(User $actor, ClinicBranch $branch, int $patient, int $id): void
    {
        $this->write($actor, $branch, $patient, function (ClinicBranch $branch, array $key) use ($actor, $id): void {
            $current = PatientAddress::query()->where($key)->whereNull('valid_to')->whereKey($id);
            (clone $current)->lockForUpdate()->firstOrFail();
            $current->update(['valid_to' => now()->utc()]);
            $this->record('patient_address.ended', $id, $actor, $branch, $key['patient_id']);
        });
    }

    private function write(User $actor, ClinicBranch $branch, int $patient, callable $change): void
    {
        try {
            DB::transaction(function () use ($actor, $branch, $patient, $change): void {
                $branch = ClinicBranch::where('clinic_id', $branch->clinic_id)->findOrFail($branch->id);
                abort_unless($this->policy->create($actor, $branch), 403);
                $current = $this->patients->clinicalPatients($branch)->lockForUpdate()->findOrFail($patient);
                if (in_array($current->status, [PatientStatus::Deceased, PatientStatus::Merged], true)) {
                    throw ValidationException::withMessages(['status' => __('This patient record is closed for editing.')]);
                }
                $change($branch, ['clinic_id' => $branch->clinic_id, 'patient_id' => $patient]);
            }, 3);
        } catch (QueryException $error) {
            if (in_array((string) $error->getCode(), ['23000', '23505'], true)
                && preg_match('/\bpatient_addresses\b/', $error->getSql())) {
                $this->invalid();
            }
            // Database exceptions may include bound address values.
            throw new RuntimeException('Patient address write failed.');
        }
    }

    private function record(string $action, int $id, User $actor, ClinicBranch $branch, int $patient): void
    {
        $event = $this->audit->record($action, 'patient_address', $id, $actor, clinicId: $branch->clinic_id);
        $this->audit->recordChanges($event, ['branch_id' => [null, (string) $branch->id], 'patient_id' => [null, (string) $patient]]);
    }

    private function rows(ClinicBranch $branch): Builder
    {
        return DB::table('patient_addresses as a')->join('administrative_areas as area', 'area.id', '=', 'a.administrative_area_id')
            ->where('a.clinic_id', $branch->clinic_id);
    }

    private function visibleRows(ClinicBranch $branch): Builder
    {
        return $this->rows($branch)
            ->join('patients as p', fn ($join) => $join->on('p.id', 'a.patient_id')->on('p.clinic_id', 'a.clinic_id'))
            ->whereIn('a.patient_id', $this->patients->clinicalPatients($branch)->select('patients.id'));
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['record' => __('Check the patient record and selected details.')]);
    }
}
