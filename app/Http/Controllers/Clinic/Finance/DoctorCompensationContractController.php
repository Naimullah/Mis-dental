<?php

namespace App\Http\Controllers\Clinic\Finance;

use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Services\Finance\DoctorCompensationContracts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class DoctorCompensationContractController
{
    public function __construct(private DoctorCompensationContracts $contracts) {}

    public function index(Request $request, Clinic $clinic): Response
    {
        $actor = $request->user();
        abort_unless($this->contracts->allows($actor, $clinic), 403);
        $create = $this->contracts->allows($actor, $clinic, Permission::CREATE_DOCTOR_COMPENSATION_CONTRACTS);
        $update = $this->contracts->allows($actor, $clinic, Permission::UPDATE_DOCTOR_COMPENSATION_CONTRACTS);

        return Inertia::render('clinic/doctor-compensation-contracts/index', [
            'url' => route('clinic.doctor-compensation-contracts.index', $clinic, false),
            'can' => compact('create', 'update'),
            'contracts' => DB::table('doctor_compensation_contracts')->where('clinic_id', $clinic->id)
                ->orderByDesc('id')->simplePaginate(25),
            'dentists' => DB::table('dentists as d')->join('employees as e', fn ($j) => $j
                ->on('d.clinic_id', 'e.clinic_id')->on('d.employee_id', 'e.id'))->where('d.clinic_id', $clinic->id)
                ->orderBy('e.last_name')->get(['d.id', 'e.first_name', 'e.last_name', 'e.employee_no']),
            'entities' => DB::table('clinic_legal_entities')->where('clinic_id', $clinic->id)->orderBy('legal_name')->get(['id', 'legal_name']),
            'currencies' => DB::table('currencies')->where('is_active', true)->orderBy('code')->pluck('code'),
        ]);
    }

    public function save(Request $request, Clinic $clinic, ?int $contract = null): RedirectResponse
    {
        $this->contracts->save($request->user(), $clinic, $contract, $request->all());

        return back(303);
    }
}
