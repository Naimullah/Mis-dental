<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Enums\SupplierInvoiceStatus;
use App\Enums\SupplierPaymentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\SupplierPaymentRequest;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\SupplierInvoice;
use App\Models\Inventory\SupplierPayment;
use App\Policies\SupplierPaymentPolicy;
use App\Services\Inventory\SupplierPayments;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class SupplierPaymentController extends Controller
{
    public function __construct(private readonly SupplierPayments $payments, private readonly SupplierPaymentPolicy $policy) {}

    public function index(Request $request, Clinic $clinic, int $invoice): Response
    {
        $allowed = $this->policy->accounts($request->user(), $clinic);
        abort_if($allowed['view'] === [], 403);
        $bill = SupplierInvoice::where('clinic_id', $clinic->id)->findOrFail($invoice);
        $payable = in_array($bill->status, [SupplierInvoiceStatus::Approved, SupplierInvoiceStatus::PartlyPaid], true);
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
            'status' => in_array($status, array_column(SupplierPaymentStatus::cases(), 'value'), true) ? $status : 'all',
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
            ->paginate(25)->appends($filters)->through(function (SupplierPayment $row) use ($payable, $allowed, $names): array {
                $pending = $payable && $row->status === SupplierPaymentStatus::Pending;

                return [
                    ...$row->only(['id', 'payment_no', 'financial_account_id', 'amount', 'journal_entry_id']),
                    'account' => $names[$row->financial_account_id] ?? '',
                    'paid_at' => $row->paid_at->utc()->format('Y-m-d\TH:i:s\Z'),
                    'status' => $row->status->value,
                    'edit' => $pending && in_array($row->financial_account_id, $allowed['update'], true),
                    'post' => $pending && in_array($row->financial_account_id, $allowed['post'], true),
                    'reverse' => $row->status === SupplierPaymentStatus::Posted && in_array($row->financial_account_id, $allowed['reverse'], true),
                ];
            });

        return Inertia::render('clinic/supplier-payments/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'invoice' => [
                ...$bill->only(['id', 'supplier_invoice_no', 'currency_code', 'total_amount']),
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

    public function store(SupplierPaymentRequest $request, Clinic $clinic, int $invoice): RedirectResponse
    {
        $this->payments->save($request->user(), $clinic, $invoice, $request->validated());

        return back();
    }

    public function update(SupplierPaymentRequest $request, Clinic $clinic, int $invoice, int $payment): RedirectResponse
    {
        $this->payments->save($request->user(), $clinic, $invoice, $request->validated(), $payment);

        return back();
    }

    public function post(SupplierPaymentRequest $request, Clinic $clinic, int $invoice, int $payment): RedirectResponse
    {
        $this->payments->post($request->user(), $clinic, $invoice, $payment,
            $request->integer('debit_account_id'), $request->integer('asset_account_id'));

        return back();
    }

    public function reverse(SupplierPaymentRequest $request, Clinic $clinic, int $invoice, int $payment): RedirectResponse
    {
        $this->payments->reverse($request->user(), $clinic, $invoice, $payment,
            $request->validated('accounting_date'), $request->validated('reason'));

        return back();
    }
}
