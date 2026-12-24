<?php

namespace App\Services\ServiceCatalog;

use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\ClinicServices\BranchServicePrice;
use App\Models\Users\User;
use App\Models\Permissions\Permission;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class BranchServicePrices
{
    public function __construct(private readonly AuditTrail $audit, private readonly BranchMembershipAccess $access) {}

    public function listing(User $actor, Clinic $clinic, ClinicBranch $branch)
    {
        abort_unless($actor->scope === 'clinic' && $actor->is_active && (int)$branch->clinic_id === (int)$clinic->id && $this->access->allows($actor,$branch,Permission::VIEW_BRANCH_SERVICE_PRICES), 403);
        return BranchServicePrice::query()->where('clinic_id',$clinic->id)->where('branch_id',$branch->id)->orderByDesc('effective_from')->paginate(20);
    }

    public function save(User $actor, Clinic $clinic, ClinicBranch $branch, ?int $id, array $data): void
    {
        $permission = $id ? Permission::UPDATE_BRANCH_SERVICE_PRICES : Permission::CREATE_BRANCH_SERVICE_PRICES;
        abort_unless($actor->scope === 'clinic' && $actor->is_active && (int)$branch->clinic_id === (int)$clinic->id && $this->access->allows($actor,$branch,$permission), 403);
        DB::transaction(function () use ($actor,$clinic,$branch,$id,$data): void {
            DB::table('clinic_services')->where('clinic_id',$clinic->id)->where('id',$data['clinic_service_id'])->firstOrFail();
            $overlap=DB::table('branch_service_prices')->where('clinic_id',$clinic->id)->where('branch_id',$branch->id)->where('clinic_service_id',$data['clinic_service_id'])->where('currency_code',$data['currency_code'])->where('is_active',true)->whereNull('deleted_at')->when($id,fn($q)=>$q->where('id','<>',$id))->where('effective_from','<=',$data['effective_to']??'9999-12-31')->where(fn($q)=>$q->whereNull('effective_to')->orWhere('effective_to','>=',$data['effective_from']))->exists();
            if($overlap && ($data['is_active']??true)) throw ValidationException::withMessages(['effective_from'=>__('Active price periods cannot overlap.')]);
            $row=[...$data,'clinic_id'=>$clinic->id,'branch_id'=>$branch->id];
            if($id) DB::table('branch_service_prices')->where('clinic_id',$clinic->id)->where('branch_id',$branch->id)->where('id',$id)->update($row);
            else $id=DB::table('branch_service_prices')->insertGetId($row);
            $this->audit->record('clinic.branch_service_price_saved','branch_service_price',$id,$actor,clinicId:$clinic->id);
        });
    }
}
