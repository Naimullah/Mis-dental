<?php

namespace App\Http\Controllers\Platform\ClinicServices;

use App\Enums\ClinicStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveClinicServicePriceRequest;
use App\Models\Clinics\Clinic;
use App\Models\ClinicServices\ClinicService;
use App\Models\Permissions\Permission;
use App\Services\ServiceCatalog\ClinicServicePrices;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Table 47: prices of one clinic service. */
class ClinicServicePriceController extends Controller
{
    public function index(Request $request, Clinic $clinic, int $clinicService, ClinicServicePrices $prices): Response
    {
        $service = ClinicService::query()->where('clinic_id', $clinic->id)->findOrFail($clinicService);
        $filters = $prices->filters($request);

        return Inertia::render('platform/tenants/clinics/services/prices', [
            'clinic' => $clinic->only(['id', 'name']),
            'service' => $service->only(['id', 'code', 'display_name', 'is_active']),
            'filters' => $filters,
            'prices' => $prices->paginate($service, $filters),
            'currencies' => DB::table('currencies')->orderBy('code')->get(['code', 'is_active']),
            'today' => ClinicServicePrices::today(),
            'canManage' => $clinic->status !== ClinicStatus::Closed && $request->user()->can(Permission::MANAGE_CLINIC_SERVICE_PRICES),
        ]);
    }

    public function store(SaveClinicServicePriceRequest $request, Clinic $clinic, int $clinicService, ClinicServicePrices $prices): RedirectResponse
    {
        $prices->create($request->user(), $clinic, $clinicService, $request->validated());

        return back();
    }

    public function update(SaveClinicServicePriceRequest $request, Clinic $clinic, int $clinicService, int $price, ClinicServicePrices $prices): RedirectResponse
    {
        $prices->update($request->user(), $clinic, $clinicService, $price, $request->validated());

        return back();
    }

    public function status(Request $request, Clinic $clinic, int $clinicService, int $price, ClinicServicePrices $prices): RedirectResponse
    {
        $request->validate(['is_active' => ['required', 'boolean'], 'unit_price' => ['missing']]);
        $prices->setActive($request->user(), $clinic, $clinicService, $price, $request->boolean('is_active'));

        return back();
    }

    public function end(Request $request, Clinic $clinic, int $clinicService, int $price, ClinicServicePrices $prices): RedirectResponse
    {
        $input = $request->validate(
            ['effective_to' => ['required', 'date_format:Y-m-d'], 'unit_price' => ['missing']],
            [], ['effective_to' => mb_strtolower(__('Effective to'))],
        );
        $prices->end($request->user(), $clinic, $clinicService, $price, $input['effective_to']);

        return back();
    }

    public function destroy(Request $request, Clinic $clinic, int $clinicService, int $price, ClinicServicePrices $prices): RedirectResponse
    {
        $prices->remove($request->user(), $clinic, $clinicService, $price);

        return back();
    }
}
