<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Enums\LaboratoryInvoiceStatus;
use App\Enums\LaboratoryPaymentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\LaboratoryPaymentRequest;
use App\Models\Clinics\Clinic;
use App\Models\Laboratory\LaboratoryInvoice;
use App\Models\Laboratory\LaboratoryPayment;
use App\Policies\LaboratoryPaymentPolicy;
use App\Services\Laboratory\LaboratoryPayments;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class LaboratoryPaymentController extends Controller
{
    public function __construct(private readonly LaboratoryPayments $payments, private readonly LaboratoryPaymentPolicy $policy) {}

    public function index(Request $request, Clinic $clinic, int $invoice): Response
    {
        $allowed = $this->policy->accounts($request->user(), $clinic);
        abort_if($allowed['view'] === [], 403);
        $bill = LaboratoryInvoice::where('clinic_id', $clinic->id)->findOrFail($invoice);
        $payable = in_array($bill->status, [LaboratoryInvoiceStatus::Approved, LaboratoryInvoiceStatus::PartlyPaid], true);
        $paid = $this->payments->paid($bill);
        $accounts = DB::table('financial_accounts')->where('clinic_id', $clinic->id)
            ->whereIn('id', $allowed['view'])->where('currency_code', $bill->currency_code)
            ->orderBy('account_name')->get(['id', 'account_name', 'is_active', 'deleted_at']);
        $names = $accounts->pluck('account_name', 'id');
        $choices = $accounts->filter(fn ($row) => $row->is_active && ! $row->deleted_at)
            ->map(fn ($row) => ['id' => $row->id, 'name' => $row->account_name,
                'create' => in_array($row->id, $allowed['create'], true),
                'update' => in_array($row->id, $allowed['update'], true)])
            ->filter(fn ($row) => $row['create'] || $row['update'])->values();

        $q = $request->query('q');
        $status = $request->query('status');
        $sort = $request->query('sort');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 40) : '',
            'status' => in_array($status, array_column(LaboratoryPaymentStatus::cases(), 'value'), true) ? $status : 'all',
            'sort' => in_array($sort, ['payment_no', 'amount', 'status', 'paid_at'], true) ? $sort : 'paid_at',
            'dir' => $request->query('dir') === 'asc' ? 'asc' : 'desc',
        ];
        $rows = $this->payments->rows($bill)->whereIn('financial_account_id', $allowed['view']);
        if ($filters['status'] !== 'all') {
            $rows->where('status', $filters['status']);
        }
        if ($filters['q'] !== '') {
            $term = strtr(mb_strtoupper($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']);
            $rows->whereRaw("payment_no LIKE ? ESCAPE '!'", ['%'.$term.'%']);
        }
        $page = $rows->orderBy($filters['sort'], $filters['dir'])->orderBy('id', $filters['dir'])
            ->paginate(25)->appends($filters)->through(function (LaboratoryPayment $row) use ($payable, $allowed, $names): array {
                $pending = $payable && $row->status === LaboratoryPaymentStatus::Pending;

                return [
                    ...$row->only(['id', 'payment_no', 'financial_account_id', 'amount', 'journal_entry_id']),
                    'account' => $names[$row->financial_account_id] ?? '',
                    'paid_at' => $row->paid_at->utc()->format('Y-m-d\TH:i:s\Z'),
                    'status' => $row->status->value,
                    'edit' => $pending && in_array($row->financial_account_id, $allowed['update'], true),
                    'post' => $pending && in_array($row->financial_account_id, $allowed['post'], true),
                    'reverse' => $row->status === LaboratoryPaymentStatus::Posted && in_array($row->financial_account_id, $allowed['reverse'], true),
                ];
            });

        return Inertia::render('clinic/laboratory-payments/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'invoice' => [
                ...$bill->only(['id', 'invoice_no', 'currency_code', 'total_amount']),
                'paid' => (string) $paid,
                'outstanding' => (string) BigDecimal::of($bill->total_amount)->minus($paid),
                'minor_units' => (int) DB::table('currencies')->where('code', $bill->currency_code)->value('minor_units'),
            ],
            'payments' => $page,
            'filters' => $filters,
            'create' => $payable && $choices->contains('create', true),
            'accounts' => $choices,
            'ledger' => $page->getCollection()->contains('post', true)
                ? DB::table('chart_of_accounts')->where('clinic_id', $clinic->id)->where('is_active', true)->whereNull('deleted_at')
                    ->whereIn('account_class', ['expense', 'asset'])
                    ->whereNotIn('id', DB::table('chart_of_accounts')->where('clinic_id', $clinic->id)
                        ->whereNull('deleted_at')->whereNotNull('parent_id')->select('parent_id'))
                    ->orderBy('code')->get(['id', 'code', 'name', 'account_class'])
                : [],
        ]);
    }

    public function store(LaboratoryPaymentRequest $request, Clinic $clinic, int $invoice): RedirectResponse
    {
        $this->payments->save($request->user(), $clinic, $invoice, $request->validated());

        return back();
    }

    public function update(LaboratoryPaymentRequest $request, Clinic $clinic, int $invoice, int $payment): RedirectResponse
    {
        $this->payments->save($request->user(), $clinic, $invoice, $request->validated(), $payment);

        return back();
    }

    public function post(LaboratoryPaymentRequest $request, Clinic $clinic, int $invoice, int $payment): RedirectResponse
    {
        $this->payments->post($request->user(), $clinic, $invoice, $payment,
            $request->integer('expense_account_id'), $request->integer('asset_account_id'));

        return back();
    }

    public function reverse(LaboratoryPaymentRequest $request, Clinic $clinic, int $invoice, int $payment): RedirectResponse
    {
        $this->payments->reverse($request->user(), $clinic, $invoice, $payment,
            $request->validated('accounting_date'), $request->validated('reason'));

        return back();
    }
}
