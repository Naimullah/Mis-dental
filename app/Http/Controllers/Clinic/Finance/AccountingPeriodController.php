<?php

namespace App\Http\Controllers\Clinic\Finance;

use App\Http\Controllers\Controller;
use App\Http\Requests\AccountingPeriodRequest;
use App\Models\Clinics\Clinic;
use App\Models\Finance\AccountingPeriod;
use App\Policies\AccountingPeriodPolicy;
use App\Services\Finance\AccountingPeriods;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class AccountingPeriodController extends Controller
{
    public function __construct(private readonly AccountingPeriods $periods, private readonly AccountingPeriodPolicy $policy) {}

    public function index(Request $request, Clinic $clinic): Response
    {
        $this->policy->authorize($request->user(), $clinic, 'view');
        $q = $request->query('q');
        $status = $request->query('status');
        $sort = $request->query('sort');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'status' => in_array($status, ['open', 'closing', 'closed', 'archived'], true) ? $status : 'all',
            'sort' => in_array($sort, ['starts_on', 'ends_on', 'status'], true) ? $sort : 'starts_on',
            'dir' => $request->query('dir') === 'asc' ? 'asc' : 'desc',
        ];
        $query = AccountingPeriod::query()->where('clinic_id', $clinic->id)->with('legalEntity:id,clinic_id,legal_name');
        if ($this->policy->abilities($request->user(), $clinic)['update']) {
            $query->select('accounting_periods.*')->selectSub(fn ($q) => $q->from('journal_entries as j')
                ->whereColumn('j.clinic_id', 'accounting_periods.clinic_id')->whereColumn('j.legal_entity_id', 'accounting_periods.legal_entity_id')
                ->where('j.status', 'draft')->whereColumn('j.accounting_date', '>=', 'accounting_periods.starts_on')
                ->where(fn ($dates) => $dates->whereNull('accounting_periods.ends_on')->orWhereColumn('j.accounting_date', '<=', 'accounting_periods.ends_on'))
                ->selectRaw('count(*)'), 'draft_journals');
        }
        if ($filters['status'] === 'archived') {
            $query->onlyTrashed();
        } elseif ($filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }
        if ($filters['q'] !== '') {
            $query->whereHas('legalEntity', fn ($entity) => $entity->where('legal_name', 'like', '%'.$filters['q'].'%'));
        }
        $entities = DB::table('clinic_legal_entities')->where('clinic_id', $clinic->id)->orderBy('legal_name')->get(['id', 'legal_name']);

        return Inertia::render('clinic/accounting-periods/index', [
            'clinic' => $clinic->only(['id', 'name']), 'filters' => $filters,
            'abilities' => $this->policy->abilities($request->user(), $clinic),
            'legalEntities' => $entities,
            'periods' => $query->orderBy($filters['sort'], $filters['dir'])->orderByDesc('id')->paginate(25)->withQueryString(),
        ]);
    }

    public function store(AccountingPeriodRequest $request, Clinic $clinic): RedirectResponse
    {
        $this->periods->create($request->user(), $clinic, $request->validated());

        return back();
    }

    public function update(AccountingPeriodRequest $request, Clinic $clinic, int $period): RedirectResponse
    {
        $this->periods->update($request->user(), $clinic, $period, $request->validated());

        return back();
    }

    public function startClosing(Request $request, Clinic $clinic, int $period): RedirectResponse
    {
        $this->periods->startClosing($request->user(), $clinic, $period);

        return back();
    }

    public function close(Request $request, Clinic $clinic, int $period): RedirectResponse
    {
        $this->periods->close($request->user(), $clinic, $period);

        return back();
    }

    public function reopen(Request $request, Clinic $clinic, int $period): RedirectResponse
    {
        $this->periods->reopen($request->user(), $clinic, $period);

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
