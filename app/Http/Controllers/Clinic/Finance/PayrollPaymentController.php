<?php

namespace App\Http\Controllers\Clinic\Finance;

use App\Http\Controllers\Controller;
use App\Http\Requests\PayrollPaymentRequest;
use App\Models\Clinics\Clinic;
use App\Models\Finance\PayrollPayment;
use App\Policies\PayrollPaymentPolicy;
use App\Services\Finance\PayrollPayments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class PayrollPaymentController extends Controller
{
    public function __construct(private readonly PayrollPayments $payments, private readonly PayrollPaymentPolicy $policy) {}

    public function index(Request $request, Clinic $clinic): Response
    {
        $can = $this->policy->abilities($request->user(), $clinic);
        abort_unless($can['view'], 403);
        $q = $request->query('q');
        $status = $request->query('status');
        $period = $request->query('period');
        $account = $request->query('account');
        $sort = $request->query('sort');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'status' => in_array($status, ['pending', 'posted', 'reversed'], true) ? $status : 'all',
            'period' => is_string($period) && ctype_digit($period) ? (int) $period : 0,
            'account' => is_string($account) && ctype_digit($account) ? (int) $account : 0,
            'sort' => in_array($sort, ['payment_no', 'paid_at'], true) ? $sort : 'paid_at',
            'dir' => $request->query('dir') === 'asc' ? 'asc' : 'desc',
        ];

        $query = PayrollPayment::query()->where('payroll_payments.clinic_id', $clinic->id)
            ->join('payrolls as p', fn ($join) => $join->on('p.clinic_id', '=', 'payroll_payments.clinic_id')->on('p.id', '=', 'payroll_payments.payroll_id'))
            ->join('employees as e', fn ($join) => $join->on('e.clinic_id', '=', 'p.clinic_id')->on('e.id', '=', 'p.employee_id'))
            ->join('payroll_periods as r', fn ($join) => $join->on('r.clinic_id', '=', 'p.clinic_id')->on('r.id', '=', 'p.period_id'));
        if ($filters['status'] !== 'all') {
            $query->where('payroll_payments.status', $filters['status']);
        }
        if ($filters['period'] !== 0) {
            $query->where('p.period_id', $filters['period']);
        }
        if ($filters['account'] !== 0) {
            $query->where('payroll_payments.financial_account_id', $filters['account']);
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(lower(payroll_payments.payment_no) LIKE ? ESCAPE '!' OR lower(e.employee_no) LIKE ? ESCAPE '!'
                OR lower(e.first_name || ' ' || e.last_name) LIKE ? ESCAPE '!')", [$term, $term, $term]);
        }
        $columns = ['payroll_payments.id', 'payroll_payments.payment_no', 'payroll_payments.financial_account_id', 'payroll_payments.currency_code',
            'payroll_payments.status', 'payroll_payments.paid_at', 'e.employee_no', 'e.first_name', 'e.last_name', 'r.start_date', 'r.end_date', 'r.legal_entity_id'];
        if ($can['view_sensitive']) {
            $columns[] = 'payroll_payments.amount';
        }
        $rows = $query->orderBy('payroll_payments.'.$filters['sort'], $filters['dir'])->orderByDesc('payroll_payments.id')
            ->paginate(20, $columns)->withQueryString()
            ->through(function (PayrollPayment $payment) use ($can): array {
                $data = ['id' => $payment->id, 'status' => $payment->status->value, 'paid_on' => substr($payment->paid_at, 0, 10)]
                    + $payment->only(['payment_no', 'financial_account_id', 'currency_code', 'employee_no', 'first_name', 'last_name', 'start_date', 'end_date', 'legal_entity_id']);

                return $can['view_sensitive'] ? $data + ['amount' => $payment->amount] : $data;
            });

        $payable = [];
        if ($can['create']) {
            $payable = DB::table('payrolls as p')
                ->join('employees as e', fn ($join) => $join->on('e.clinic_id', '=', 'p.clinic_id')->on('e.id', '=', 'p.employee_id'))
                ->join('payroll_periods as r', fn ($join) => $join->on('r.clinic_id', '=', 'p.clinic_id')->on('r.id', '=', 'p.period_id'))
                ->where('p.clinic_id', $clinic->id)->where('p.status', 'approved')->where('p.net_snapshot', '>', 0)
                ->whereNotExists(fn ($sub) => $sub->from('payroll_payments as x')->whereColumn('x.clinic_id', 'p.clinic_id')
                    ->whereColumn('x.payroll_id', 'p.id')->where('x.status', 'pending'))
                ->orderByDesc('r.start_date')->orderBy('e.employee_no')->limit(500)
                ->selectRaw('p.id, p.currency_code, CAST(p.net_snapshot AS TEXT) AS net, e.employee_no, e.first_name, e.last_name, r.start_date, r.end_date, r.legal_entity_id')
                ->get();
            $totals = $this->payments->postedTotals($clinic->id, $payable->pluck('id')->all());
            foreach ($payable as $option) {
                $option->remaining = (string) \Brick\Math\BigDecimal::of($option->net)->minus($totals[$option->id] ?? 0);
            }
        }

        return Inertia::render('clinic/payroll-payments/index', [
            'clinic' => $clinic->only(['id', 'name']), 'filters' => $filters, 'abilities' => $can, 'payments' => $rows, 'payable' => $payable,
            'accounts' => DB::table('financial_accounts')->where('clinic_id', $clinic->id)->orderBy('account_name')
                ->get(['id', 'account_name', 'currency_code', 'legal_entity_id', 'is_active']),
            'periods' => DB::table('payroll_periods')->where('clinic_id', $clinic->id)->whereNull('deleted_at')->orderByDesc('start_date')
                ->get(['id', 'start_date', 'end_date']),
        ]);
    }

    public function store(PayrollPaymentRequest $request, Clinic $clinic): RedirectResponse
    {
        $this->payments->create($request->user(), $clinic, $request->validated());

        return back();
    }

    public function update(PayrollPaymentRequest $request, Clinic $clinic, int $payment): RedirectResponse
    {
        $this->payments->update($request->user(), $clinic, $payment, $request->validated());

        return back();
    }

    public function cancel(Request $request, Clinic $clinic, int $payment): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $this->payments->cancel($request->user(), $clinic, $payment, $data['reason']);

        return back();
    }

    public function post(Request $request, Clinic $clinic, int $payment): RedirectResponse
    {
        $this->payments->post($request->user(), $clinic, $payment);

        return back();
    }

    public function reverse(Request $request, Clinic $clinic, int $payment): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500'], 'reference' => ['required', 'string', 'max:100']]);
        $this->payments->reverse($request->user(), $clinic, $payment, $data['reason'], $data['reference']);

        return back();
    }
}
