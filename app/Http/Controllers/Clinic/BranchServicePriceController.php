<?php

namespace App\Http\Controllers\Clinic;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveBranchServicePriceRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Services\ServiceCatalog\BranchServicePrices;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

final class BranchServicePriceController extends Controller
{
    public function index(Request $request, Clinic $clinic, ClinicBranch $branch, BranchServicePrices $prices)
    {
        return Inertia::render('clinic/branch-service-prices/index', ['prices'=>$prices->listing($request->user(),$clinic,$branch), 'branch'=>$branch->only(['id','name']), 'url'=>route('clinic.branch-service-prices.index',[$clinic,$branch],false), 'canCreate'=>$request->user()->can(Permission::CREATE_BRANCH_SERVICE_PRICES), 'canUpdate'=>$request->user()->can(Permission::UPDATE_BRANCH_SERVICE_PRICES)]);
    }

    public function store(SaveBranchServicePriceRequest $request, Clinic $clinic, ClinicBranch $branch, BranchServicePrices $prices): RedirectResponse
    {
        $prices->save($request->user(),$clinic,$branch,null,$request->validated());
        return back();
    }

    public function update(SaveBranchServicePriceRequest $request, Clinic $clinic, ClinicBranch $branch, int $price, BranchServicePrices $prices): RedirectResponse
    {
        $prices->save($request->user(),$clinic,$branch,$price,$request->validated());
        return back();
    }
}
