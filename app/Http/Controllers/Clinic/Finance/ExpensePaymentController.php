<?php

namespace App\Http\Controllers\Clinic\Finance;

use App\Enums\ExpensePaymentStatus;
use App\Enums\ExpenseStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\ExpensePaymentRequest;
use App\Models\Clinics\Clinic;
use App\Models\Finance\ExpensePayment;
use App\Policies\ExpensePaymentPolicy;
use App\Services\Finance\ExpensePayments;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class ExpensePaymentController extends Controller
{
    public function __construct(private readonly ExpensePayments $payments, private readonly ExpensePaymentPolicy $policy) {}

    public function index(Request $request, Clinic $clinic, int $expense): Response
    {
        $access = $this->policy->access($request->user(), $clinic);
        $parent = $this->policy->parentExpense($clinic, $expense, $access['view']);
        $q = $request->query('q');
        $status = $request->query('status');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'status' => is_string($status) && ExpensePaymentStatus::tryFrom($status) ? $status : 'all',
            'sort' => $request->query('sort') === 'amount' ? 'amount' : 'paid_at',
            'dir' => $request->query('dir') === 'asc' ? 'asc' : 'desc',
        ];
        $query = ExpensePayment::query()->where('expense_payments.clinic_id', $clinic->id)->where('expense_id', $parent->id)
            ->join('financial_accounts as a', fn ($join) => $join->on('a.clinic_id', '=', 'expense_payments.clinic_id')
                ->on('a.id', '=', 'expense_payments.financial_account_id'))
            ->select(['expense_payments.*', 'a.account_name']);
        if ($filters['status'] !== 'all') {
            $query->where('expense_payments.status', $filters['status']);
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("lower(a.account_name) LIKE ? ESCAPE '!'", [$term]);
        }
        $rows = $query->orderBy('expense_payments.'.$filters['sort'], $filters['dir'])->orderByDesc('expense_payments.id')
            ->paginate(20)->appends($filters)
            ->through(fn (ExpensePayment $payment): array => [
                'id' => $payment->id, 'financial_account_id' => $payment->financial_account_id,
                'account_name' => $payment->getAttribute('account_name'), 'amount' => $payment->amount,
                'status' => $payment->status->value, 'paid_on' => substr($payment->paid_at, 0, 10),
            ]);
        $paid = $this->payments->paid($parent);
        $payable = in_array($parent->status, [ExpenseStatus::Approved, ExpenseStatus::PartlyPaid], true);
        $can = fn (string $action): bool => in_array($parent->branch_id, $access[$action], true);
        $abilities = ['create' => $payable && $can('create'), 'update' => $can('update'), 'post' => $can('post'), 'reverse' => $can('reverse')];
        $entity = DB::table('clinic_branches')->where('clinic_id', $clinic->id)->where('id', $parent->branch_id)->value('legal_entity_id');

        return Inertia::render('clinic/expenses/payments', [
            'clinic' => $clinic->only(['id', 'name']),
            'expense' => [
                ...$parent->only(['id', 'expense_no', 'title', 'currency_code', 'amount']),
                'status' => $parent->status->value,
                'paid' => (string) $paid,
                'unpaid' => (string) BigDecimal::of($parent->amount)->minus($paid),
            ],
            'payments' => $rows,
            'accounts' => $abilities['create'] || $abilities['update']
                ? DB::table('financial_accounts')->where('clinic_id', $clinic->id)->where('legal_entity_id', $entity)
                    ->where('currency_code', $parent->currency_code)->where('is_active', true)->whereNull('deleted_at')
                    ->where(fn ($query) => $query->whereNull('branch_id')->orWhere('branch_id', $parent->branch_id))
                    ->orderBy('account_name')->get(['id', 'account_name'])
                : [],
            'filters' => $filters,
            'abilities' => $abilities,
        ]);
    }

    public function store(ExpensePaymentRequest $request, Clinic $clinic, int $expense): RedirectResponse
    {
        $this->payments->create($request->user(), $clinic, $expense, $request->validated());

        return back();
    }

    public function update(ExpensePaymentRequest $request, Clinic $clinic, int $expense, int $payment): RedirectResponse
    {
        $this->payments->update($request->user(), $clinic, $expense, $payment, $request->validated());

        return back();
    }

    public function cancel(ExpensePaymentRequest $request, Clinic $clinic, int $expense, int $payment): RedirectResponse
    {
        $this->payments->cancel($request->user(), $clinic, $expense, $payment, $request->validated('reason'));

        return back();
    }

    public function post(ExpensePaymentRequest $request, Clinic $clinic, int $expense, int $payment): RedirectResponse
    {
        $this->payments->post($request->user(), $clinic, $expense, $payment);

        return back();
    }

    public function reverse(ExpensePaymentRequest $request, Clinic $clinic, int $expense, int $payment): RedirectResponse
    {
        $this->payments->reverse($request->user(), $clinic, $expense, $payment, $request->validated('reason'));

        return back();
    }
}
