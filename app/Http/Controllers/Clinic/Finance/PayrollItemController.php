<?php

namespace App\Http\Controllers\Clinic\Finance;

use App\Enums\PayrollItemType;
use App\Http\Controllers\Controller;
use App\Http\Requests\PayrollItemRequest;
use App\Models\Clinics\Clinic;
use App\Models\Finance\Payroll;
use App\Models\Finance\PayrollItem;
use App\Policies\PayrollItemPolicy;
use App\Services\Finance\PayrollCommissions;
use App\Services\Finance\PayrollItems;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class PayrollItemController extends Controller
{
    public function __construct(private readonly PayrollItems $items, private readonly PayrollItemPolicy $policy) {}

    public function index(Request $request, Clinic $clinic, int $payroll, PayrollCommissions $commissions): Response
    {
        $can = $this->policy->abilities($request->user(), $clinic);
        abort_unless($can['view'], 403);
        $row = Payroll::query()->where('clinic_id', $clinic->id)->findOrFail($payroll);
        $period = DB::table('payroll_periods')->where('clinic_id', $clinic->id)->where('id', $row->period_id)->first();
        abort_if($period === null, 404);
        $employee = DB::table('employees')->where('clinic_id', $clinic->id)->where('id', $row->employee_id)->first(['employee_no', 'first_name', 'last_name']);

        $q = $request->query('q');
        $type = $request->query('type');
        $sort = $request->query('sort');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'type' => is_string($type) && PayrollItemType::tryFrom($type) ? $type : 'all',
            'sort' => $sort === 'item_type' ? 'item_type' : 'id',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
        ];
        $query = PayrollItem::query()->where('clinic_id', $clinic->id)->where('payroll_id', $row->id);
        if ($filters['type'] !== 'all') {
            $query->where('item_type', $filters['type']);
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("lower(description) LIKE ? ESCAPE '!'", [$term]);
        }
        $rows = $query->orderBy($filters['sort'], $filters['dir'])->orderBy('id')->paginate(20)->withQueryString()
            ->through(fn (PayrollItem $item): array => $item->makeVisible('amount')->only(['id', 'item_type', 'description', 'amount', 'commission_entry_id']));

        $draft = $row->status->value === 'draft' && $period->status === 'processing';

        return Inertia::render('clinic/payrolls/items', [
            'clinic' => $clinic->only(['id', 'name']), 'filters' => $filters, 'abilities' => $can, 'items' => $rows, 'editable' => $draft,
            'payroll' => ['id' => $row->id, 'status' => $row->status->value, 'start_date' => $period->start_date, 'end_date' => $period->end_date]
                + (array) $employee + $row->makeVisible(['gross_snapshot', 'deduction_snapshot', 'net_snapshot'])
                    ->only(['currency_code', 'gross_snapshot', 'deduction_snapshot', 'net_snapshot']),
            'commissions' => $draft && $can['create']
                ? $commissions->eligible($clinic, $period, $row->employee_id, $row->currency_code)
                    ->orderBy('e.accrued_on')->orderBy('e.id')->limit(100)->get(['e.id', 'e.accrued_on', 'e.earned_amount'])
                : [],
        ]);
    }

    public function store(PayrollItemRequest $request, Clinic $clinic, int $payroll): RedirectResponse
    {
        $data = $request->validated();
        $this->items->create($request->user(), $clinic, $payroll, PayrollItemType::from($data['item_type']), $data['description'] ?? null,
            isset($data['amount']) ? (string) $data['amount'] : null, isset($data['commission_entry_id']) ? (int) $data['commission_entry_id'] : null);

        return back();
    }

    public function update(PayrollItemRequest $request, Clinic $clinic, int $payroll, int $item): RedirectResponse
    {
        $data = $request->validated();
        $this->items->update($request->user(), $clinic, $payroll, $item, PayrollItemType::from($data['item_type']), $data['description'] ?? null,
            isset($data['amount']) ? (string) $data['amount'] : null);

        return back();
    }

    public function destroy(Request $request, Clinic $clinic, int $payroll, int $item): RedirectResponse
    {
        $this->items->remove($request->user(), $clinic, $payroll, $item);

        return back();
    }
}
