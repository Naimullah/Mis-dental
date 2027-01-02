<?php

namespace App\Services\Finance;

use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Clinics\ClinicManagementAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class DoctorCompensationContracts
{
    public function __construct(private AuditTrail $audit, private ClinicManagementAccess $access) {}

    public function allows(User $actor, Clinic $clinic, string $permission = Permission::VIEW_DOCTOR_COMPENSATION_CONTRACTS): bool
    {
        try {
            $this->access->authorize($actor, $clinic, $permission);

            return true;
        } catch (HttpException) {
            return false;
        }
    }

    public function save(User $actor, Clinic $clinic, ?int $id, array $data): int
    {
        return DB::transaction(function () use ($actor, $clinic, $id, $data): int {
            DB::table('clinics')->where('id', $clinic->id)->lockForUpdate()->firstOrFail();
            $this->access->authorize($actor, $clinic, Permission::VIEW_DOCTOR_COMPENSATION_CONTRACTS);
            $this->access->authorize($actor, $clinic, $id ? Permission::UPDATE_DOCTOR_COMPENSATION_CONTRACTS : Permission::CREATE_DOCTOR_COMPENSATION_CONTRACTS);
            $contracts = DB::table('doctor_compensation_contracts')->where('clinic_id', $clinic->id);
            $before = $id ? (clone $contracts)->where('id', $id)->lockForUpdate()->firstOrFail() : null;
            abort_if($before && ($before->status === 'ended' || $before->signed_reference), 409);

            $signature = [
                'signed_reference' => ['required', 'string', 'max:120', 'regex:/\A[\pL\pN][\pL\pN ._\/-]*\z/u'],
                'signed_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            ];
            if ($before?->status === 'approved') {
                // A legacy approval may be attested, but its original terms and approver stay intact.
                $row = Validator::make($data, $signature)->validate();
            } else {
                $salary = in_array($data['compensation_type'] ?? null, ['salary', 'mixed'], true);
                $variable = in_array($data['compensation_type'] ?? null, ['commission', 'mixed'], true);
                $row = Validator::make($data, [
                    'dentist_id' => ['required', 'integer', Rule::exists('dentists', 'id')->where('clinic_id', $clinic->id)],
                    'legal_entity_id' => ['required', 'integer', Rule::exists('clinic_legal_entities', 'id')->where('clinic_id', $clinic->id)],
                    'currency_code' => ['required', 'string', Rule::exists('currencies', 'code')->where('is_active', true)],
                    'compensation_type' => ['required', 'in:commission,mixed,salary'],
                    'base_salary' => [$salary ? 'required' : 'prohibited', 'nullable', 'regex:/^\d{1,15}(\.\d{1,4})?$/D'],
                    'commission_basis' => [$variable ? 'required' : 'prohibited', 'nullable', 'in:gross_collected,net_collected,service_fee'],
                    'commission_percent' => [$variable ? 'required' : 'prohibited', 'nullable', 'numeric', 'between:0,100', 'regex:/^\d{1,3}(\.\d{1,5})?$/D'],
                    'effective_from' => ['required', 'date_format:Y-m-d'],
                    'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
                    'status' => ['required', 'in:draft,approved'],
                ] + (($data['status'] ?? '') === 'approved' ? $signature : []))->validate();
                $row += ['base_salary' => null, 'commission_basis' => null, 'commission_percent' => null, 'effective_to' => null];
                $row['approved_by'] = $row['status'] === 'approved' ? $actor->id : null;
            }
            $terms = $row + (array) $before;
            if ($terms['status'] === 'approved') {
                if ($terms['effective_to'] && $terms['signed_on'] > $terms['effective_to']) {
                    throw ValidationException::withMessages(['signed_on' => __('Check the signature date.')]);
                }
                $overlap = (clone $contracts)->where('dentist_id', $terms['dentist_id'])->where('status', 'approved')
                    ->when($id, fn ($q) => $q->where('id', '<>', $id))->where('effective_from', '<=', $terms['effective_to'] ?? '9999-12-31')
                    ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $terms['effective_from']))->exists();
                if ($overlap) {
                    throw ValidationException::withMessages(['effective_from' => __('Approved contracts cannot overlap.')]);
                }
            }

            if ($id) {
                $contracts->where('id', $id)->update($row);
            } else {
                $id = $contracts->insertGetId(['clinic_id' => $clinic->id] + $row);
            }
            $log = $this->audit->record($before ? 'clinic.doctor_compensation_updated' : 'clinic.doctor_compensation_created',
                'doctor_compensation_contract', $id, $actor, clinicId: $clinic->id);
            $this->audit->recordChanges($log, [
                'status' => [$before?->status, $terms['status']],
                'signed_on' => [$before?->signed_on, $terms['signed_on'] ?? null],
                'dentist_id' => [$before ? (string) $before->dentist_id : null, (string) $terms['dentist_id']],
            ]);

            return (int) $id;
        });
    }
}
