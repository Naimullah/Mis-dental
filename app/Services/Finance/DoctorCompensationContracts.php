<?php

namespace App\Services\Finance;

use App\Models\Clinics\Clinic;
use App\Models\Users\User;
use App\Models\Permissions\Permission;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class DoctorCompensationContracts
{
    public function __construct(private readonly AuditTrail $audit) {}

    public function save(User $actor, Clinic $clinic, ?int $id, array $data): int
    {
        $permission = $id ? Permission::UPDATE_DOCTOR_COMPENSATION_CONTRACTS : Permission::CREATE_DOCTOR_COMPENSATION_CONTRACTS;
        abort_unless($actor->can($permission), 403);
        return DB::transaction(function () use ($actor,$clinic,$id,$data): int {
            DB::table('clinics')->where('id',$clinic->id)->lockForUpdate()->first();
            $row = ['clinic_id'=>$clinic->id,'dentist_id'=>$data['dentist_id'],'legal_entity_id'=>$data['legal_entity_id'],
                'compensation_type'=>$data['compensation_type'],'base_salary'=>$data['base_salary']??null,
                'commission_percent'=>$data['commission_percent']??null,'commission_basis'=>$data['commission_basis']??null,
                'currency_code'=>$data['currency_code'],'effective_from'=>$data['effective_from'],'effective_to'=>$data['effective_to']??null];
            if ($row['effective_to'] && $row['effective_to'] < $row['effective_from']) throw ValidationException::withMessages(['effective_to'=>__('End date precedes start date.')]);
            if (($data['status']??'draft') === 'approved') {
                $overlap=DB::table('doctor_compensation_contracts')->where('clinic_id',$clinic->id)->where('dentist_id',$row['dentist_id'])->where('status','approved')->when($id,fn($q)=>$q->where('id','<>',$id))->where('effective_from','<=',$row['effective_to']??'9999-12-31')->where(fn($q)=>$q->whereNull('effective_to')->orWhere('effective_to','>=',$row['effective_from']))->exists();
                if($overlap) throw ValidationException::withMessages(['effective_from'=>__('Approved contracts cannot overlap.')]);
            }
            $row['status']=$data['status']??'draft'; $row['approved_by']=$row['status']==='approved'?$actor->id:null;
            if($id){DB::table('doctor_compensation_contracts')->where('clinic_id',$clinic->id)->where('id',$id)->update($row);$key=$id;$action='updated';}
            else {$key=DB::table('doctor_compensation_contracts')->insertGetId($row);$action='created';}
            $this->audit->record('clinic.doctor_compensation_'.$action,'doctor_compensation_contract',$key,$actor,clinicId:$clinic->id);
            return (int)$key;
        });
    }
}
