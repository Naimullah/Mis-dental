<?php

namespace App\Services\Patients;

use App\Enums\PatientStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\MedicalConditions\MedicalCondition;
use App\Models\Patients\PatientMedicalCondition;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Policies\PatientBranchAccessPolicy;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PatientMedicalConditionService
{
    public function __construct(private BranchMembershipAccess $access, private PatientBranchAccessPolicy $policy, private AuditTrail $audit) {}

    public function profile(ClinicBranch $branch, int $patient, array $permissions): ?array
    {
        if (array_diff([Permission::VIEW_PATIENTS, Permission::VIEW_SENSITIVE_PATIENT_DATA, Permission::VIEW_PATIENT_MEDICAL_CONDITIONS], $permissions)) {
            return null;
        }
        $records = PatientMedicalCondition::where(['clinic_id' => $branch->clinic_id, 'patient_id' => $patient])
            ->orderByDesc('onset_on')->orderByDesc('id')->get(['id', 'condition_id', 'onset_on', 'resolved_on', 'notes', 'status']);
        $create = in_array(Permission::CREATE_PATIENT_MEDICAL_CONDITIONS, $permissions, true);
        $options = MedicalCondition::withTrashed()->whereIn('id', $records->pluck('condition_id'))
            ->when($create, fn ($q) => $q->orWhere(fn ($q) => $q->where('is_active', true)->whereNull('deleted_at')))
            ->orderBy('name')->get(['id', 'name', 'is_active', 'deleted_at']);
        $locale = app()->getLocale();
        $fallback = config('app.fallback_locale', 'en');
        $labels = DB::table('medical_condition_translations')->whereIn('condition_id', $options->pluck('id'))
            ->whereIn('locale_code', [$locale, $fallback])->whereNull('deleted_at')
            ->get(['condition_id', 'locale_code', 'display_name'])->groupBy('condition_id')
            ->map(fn ($rows) => $rows->pluck('display_name', 'locale_code'));

        $events = DB::table('patient_condition_events')->where('clinic_id', $branch->clinic_id)->where('patient_id', $patient)
            ->whereIn('entry_id', $records->pluck('id'))->orderByDesc('id')
            ->get(['entry_id', 'from_status', 'to_status', 'previous_resolved_on', 'resolved_on', 'occurred_at', 'notes_changed'])
            ->groupBy('entry_id');
        foreach ($records as $record) {
            $record->setAttribute('history', $events->get($record->id, []));
        }

        return ['rows' => $records->makeVisible(['condition_id','notes','onset_on','resolved_on','history']), 'canCreate' => $create,
            'canUpdate' => in_array(Permission::UPDATE_PATIENT_MEDICAL_CONDITIONS, $permissions, true),
            'options' => $options->map(fn ($item) => ['id' => $item->id, 'name' => $labels[$item->id][$locale] ?? $labels[$item->id][$fallback] ?? $item->name, 'active' => $item->is_active && ! $item->trashed()])];
    }

    public function save(User $actor, ClinicBranch $branch, int $patientId, ?int $id, array $data): void
    {
        DB::transaction(function () use ($actor, $branch, $patientId, $id, $data) {
            $required = [Permission::VIEW_PATIENTS, Permission::VIEW_SENSITIVE_PATIENT_DATA, Permission::VIEW_PATIENT_MEDICAL_CONDITIONS,
                $id === null ? Permission::CREATE_PATIENT_MEDICAL_CONDITIONS : Permission::UPDATE_PATIENT_MEDICAL_CONDITIONS];
            abort_if(array_diff($required, $this->access->permissions($actor, $branch)), 403);
            $patient = $this->policy->clinicalPatients($branch)->lockForUpdate()->findOrFail($patientId);
            if (in_array($patient->status, [PatientStatus::Deceased, PatientStatus::Merged], true)) {
                throw ValidationException::withMessages(['status' => __('This patient record is closed for editing.')]);
            }
            $key = ['clinic_id' => $branch->clinic_id, 'patient_id' => $patientId];
            $query = PatientMedicalCondition::where($key);
            if ($id === null) {
                $condition = MedicalCondition::whereKey($data['condition_id'])->where('is_active', true)->lockForUpdate()->first();
                if (! $condition || $query->where('condition_id', $condition->id)->where(fn ($q) => $q
                    ->where('status', 'active')->orWhere('resolved_on', '>=', $data['onset_on']))->exists()) {
                    throw ValidationException::withMessages(['condition_id' => __('Select an available condition.')]);
                }
                $row = new PatientMedicalCondition;
                $row->forceFill($key + ['condition_id' => $condition->id, 'onset_on' => $data['onset_on'], 'status' => 'active', 'recorded_by' => $actor->id]);
            } else {
                $row = $query->lockForUpdate()->findOrFail($id);
                if ($row->status === 'resolved' && $data['status'] !== 'entered_in_error') {
                    $next = PatientMedicalCondition::where($key)->where('condition_id', $row->condition_id)
                        ->where('id', '>', $id)->where('status', '!=', 'entered_in_error')->min('onset_on');
                    if ($next && ($data['status'] === 'active' || $data['resolved_on'] >= $next)) {
                        throw ValidationException::withMessages(['status' => __('Invalid condition change.')]);
                    }
                }
                if ($row->status === 'entered_in_error' || ($data['status'] === 'resolved' && $data['resolved_on'] < $row->onset_on)) {
                    throw ValidationException::withMessages(['status' => __('Invalid condition change.')]);
                }
                $row->status = $data['status'];
                $row->resolved_on = $row->status === 'resolved' ? $data['resolved_on'] : null;
            }
            if (array_key_exists('notes', $data)) {
                $row->notes = $data['notes'];
            }
            if (! $row->isDirty()) {
                return;
            }
            $prior = $row->getOriginal('status');
            $previous = $row->getOriginal('resolved_on');
            $changed = $row->isDirty('notes');
            $priorNotes = $row->getOriginal('notes');
            throw_unless($row->save(), new \RuntimeException('Condition save failed.'));
            DB::table('patient_condition_events')->insert($key + [
                'entry_id' => $row->id, 'actor_id' => $actor->id, 'occurred_at' => now()->utc(),
                'from_status' => $prior, 'to_status' => $row->status, 'onset_on' => $row->onset_on,
                'previous_resolved_on' => $previous, 'resolved_on' => $row->resolved_on,
                'notes_changed' => $changed, 'previous_notes_encrypted' => $changed && $priorNotes !== null ? Crypt::encryptString($priorNotes) : null,
            ]);
            $event = $this->audit->record('patient_medical_condition.'.($id === null ? 'created' : 'updated'), 'patient_medical_condition', $row->id, $actor, clinicId: $branch->clinic_id);
            $this->audit->recordChanges($event, ['branch_id' => [null, (string) $branch->id], 'status' => [$prior, $row->status]]);
        }, 3);
    }
}
