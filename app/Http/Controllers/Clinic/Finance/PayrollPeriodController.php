<?php

namespace App\Http\Controllers\Clinic\Finance;

use App\Http\Controllers\Controller;
use App\Http\Requests\PayrollPeriodRequest;
use App\Models\Clinics\Clinic;
use App\Models\Finance\PayrollPeriod;
use App\Policies\PayrollPeriodPolicy;
use App\Services\Finance\PayrollPeriods;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class PayrollPeriodController extends Controller
{
    public function __construct(private readonly PayrollPeriods $periods, private readonly PayrollPeriodPolicy $policy) {}

    public function index(Request $request, Clinic $clinic): Response
    {
        $this->policy->authorize($request->user(), $clinic, 'view');
        $q = $request->query('q');
        $status = $request->query('status');
        $sort = $request->query('sort');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'status' => in_array($status, ['open', 'processing', 'closed', 'archived'], true) ? $status : 'all',
            'sort' => in_array($sort, ['start_date', 'end_date', 'payment_due_on', 'status'], true) ? $sort : 'start_date',
            'dir' => $request->query('dir') === 'asc' ? 'asc' : 'desc',
        ];
        $query = PayrollPeriod::query()->where('clinic_id', $clinic->id)->with('legalEntity:id,clinic_id,legal_name');
        if ($filters['status'] === 'archived') {
            $query->onlyTrashed();
        } elseif ($filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }
        if ($filters['q'] !== '') {
            $query->whereHas('legalEntity', fn ($entity) => $entity->where('legal_name', 'like', '%'.$filters['q'].'%'));
        }

        return Inertia::render('clinic/payroll-periods/index', [
            'clinic' => $clinic->only(['id', 'name']), 'filters' => $filters,
            'abilities' => $this->policy->abilities($request->user(), $clinic),
            // Only registered entities can be chosen; the service checks this again.
            'legalEntities' => DB::table('clinic_legal_entities')->where('clinic_id', $clinic->id)
                ->where('registration_status', 'registered')->orderBy('legal_name')->get(['id', 'legal_name']),
            'periods' => $query->orderBy($filters['sort'], $filters['dir'])->orderByDesc('id')->paginate(25)->withQueryString(),
        ]);
    }

    public function store(PayrollPeriodRequest $request, Clinic $clinic): RedirectResponse
    {
        $this->periods->create($request->user(), $clinic, $request->validated());

        return back();
    }

    public function update(PayrollPeriodRequest $request, Clinic $clinic, int $period): RedirectResponse
    {
        $this->periods->update($request->user(), $clinic, $period, $request->validated());

        return back();
    }

    public function startProcessing(Request $request, Clinic $clinic, int $period): RedirectResponse
    {
        $this->periods->startProcessing($request->user(), $clinic, $period);

        return back();
    }

    public function returnToOpen(Request $request, Clinic $clinic, int $period): RedirectResponse
    {
        $this->periods->returnToOpen($request->user(), $clinic, $period);

        return back();
    }

    public function close(Request $request, Clinic $clinic, int $period): RedirectResponse
    {
        $this->periods->close($request->user(), $clinic, $period);

        return back();
    }

    public function destroy(Request $request, Clinic $clinic, int $period): RedirectResponse
    {
        $this->periods->delete($request->user(), $clinic, $period);

        return back();
    }

    public function restore(Request $request, Clinic $clinic, int $period): RedirectResponse
    {
        $this->periods->restore($request->user(), $clinic, $period);

        return back();
    }
}
