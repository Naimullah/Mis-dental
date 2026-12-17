<?php

namespace App\Http\Controllers\Platform\Clinics;

use App\Enums\ClinicAddressType;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveClinicAddressRequest;
use App\Models\AdministrativeAreas\AdministrativeArea;
use App\Models\Clinics\Clinic;
use App\Models\Clinics\ClinicAddress;
use App\Models\Countries\Country;
use App\Models\Permissions\Permission;
use App\Services\Clinics\ClinicAddressQuery;
use App\Services\Clinics\ClinicAddressService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** T01.04 head office and correspondence addresses. There is no delete route. */
class ClinicAddressController extends Controller
{
    public function __construct(private readonly ClinicAddressService $service) {}

    public function index(Request $request, ClinicAddressQuery $query): Response
    {
        $filters = $query->filters($request);

        return Inertia::render('platform/tenants/clinic-addresses/index', [
            'addresses' => $query->paginate($filters),
            'filters' => $filters,
            'clinics' => Clinic::query()->orderBy('name')->orderBy('id')->get(['id', 'name', 'status']),
            'countries' => Country::query()->orderBy('english_name')->orderBy('iso2')->get(['iso2', 'english_name']),
            'types' => array_map(fn (ClinicAddressType $type): array => ['value' => $type->value, 'label' => $type->label()], ClinicAddressType::cases()),
            'canManage' => $request->user()->can(Permission::MANAGE_CLINIC_ADDRESSES),
        ]);
    }

    /** Active areas of one country, for the address form. */
    public function areas(Request $request): JsonResponse
    {
        $country = $request->query('country');
        abort_unless(is_string($country) && preg_match('/\A[A-Z]{2}\z/', $country) === 1, 422);

        return response()->json(AdministrativeArea::query()
            ->where('country_code', $country)->where('is_active', true)
            ->orderBy('canonical_name')->orderBy('id')->limit(500)
            ->get(['id', 'canonical_name', 'level_code']));
    }

    public function store(SaveClinicAddressRequest $request, Clinic $clinic): RedirectResponse
    {
        $this->service->save($request->user(), $clinic, null, $request->validated());

        return back();
    }

    public function update(SaveClinicAddressRequest $request, Clinic $clinic, ClinicAddress $address): RedirectResponse
    {
        $this->service->save($request->user(), $clinic, $address->id, $request->validated());

        return back();
    }
}
