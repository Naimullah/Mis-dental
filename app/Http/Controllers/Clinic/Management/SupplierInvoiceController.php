<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Enums\SupplierInvoiceStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\SupplierInvoiceRequest;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\SupplierInvoice;
use App\Policies\SupplierInvoiceItemPolicy;
use App\Policies\SupplierInvoicePolicy;
use App\Policies\SupplierPaymentPolicy;
use App\Services\Inventory\SupplierInvoices;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class SupplierInvoiceController extends Controller
{
    public function __construct(private readonly SupplierInvoices $invoices, private readonly SupplierInvoicePolicy $policy) {}

    public function index(Request $request, Clinic $clinic): Response
    {
        $actor = $request->user();
        $this->policy->authorize($actor, $clinic, 'view');
        $abilities = [];
        foreach (['create', 'update', 'approve', 'void'] as $action) {
            $abilities[$action] = $this->policy->allows($actor, $clinic, $action);
        }
        $abilities['lines'] = app(SupplierInvoiceItemPolicy::class)->allows($actor, $clinic, 'view');
        $abilities['payments'] = (bool) app(SupplierPaymentPolicy::class)->accounts($actor, $clinic)['view'];
        $q = $request->query('q');
        $status = $request->query('status');
        $currency = $request->query('currency');
        $sort = $request->query('sort');
        $date = function (string $key) use ($request): string {
            $value = $request->query($key);

            return is_string($value) && preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $part)
                && checkdate((int) $part[2], (int) $part[3], (int) $part[1]) ? $value : '';
        };
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 40) : '',
            'supplier' => (string) (filter_var($request->query('supplier'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: ''),
            'status' => in_array($status, array_column(SupplierInvoiceStatus::cases(), 'value'), true) ? $status : 'all',
            'currency' => is_string($currency) && preg_match('/\A[A-Z]{3}\z/', $currency) ? $currency : '',
            'from' => $date('from'),
            'to' => $date('to'),
            'sort' => in_array($sort, ['invoice_date', 'supplier_invoice_no', 'total_amount', 'status'], true) ? $sort : 'invoice_date',
            'dir' => $request->query('dir') === 'asc' ? 'asc' : 'desc',
        ];

        $query = SupplierInvoice::where('clinic_id', $clinic->id);
        foreach (['supplier' => 'supplier_id', 'currency' => 'currency_code'] as $filter => $column) {
            if ($filters[$filter] !== '') {
                $query->where($column, $filters[$filter]);
            }
        }
        if ($filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }
        if ($filters['from'] !== '') {
            $query->where('invoice_date', '>=', $filters['from']);
        }
        if ($filters['to'] !== '') {
            $query->where('invoice_date', '<=', $filters['to']);
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("lower(supplier_invoice_no) LIKE ? ESCAPE '!'", [$term]);
        }

        // Archived suppliers stay readable and filterable, but cannot be chosen.
        $suppliers = DB::table('suppliers')->where('clinic_id', $clinic->id)->orderBy('legal_name')->orderBy('id')
            ->get(['id', 'legal_name as name', 'deleted_at'])
            ->map(fn (object $row): array => ['id' => (int) $row->id, 'name' => $row->name, 'selectable' => $row->deleted_at === null]);
        $names = $suppliers->pluck('name', 'id');

        return Inertia::render('clinic/supplier-invoices/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'abilities' => $abilities,
            'filters' => $filters,
            'today' => $this->invoices->today($clinic),
            'suppliers' => $suppliers,
            'currencies' => DB::table('currencies')->orderBy('code')
                ->where(fn ($match) => $match->where('is_active', true)->orWhereIn('code',
                    DB::table('supplier_invoices')->where('clinic_id', $clinic->id)->select('currency_code')))
                ->get(['code', 'minor_units', 'is_active'])
                ->map(fn (object $row): array => ['code' => $row->code, 'minor_units' => (int) $row->minor_units, 'selectable' => (bool) $row->is_active]),
            'invoices' => $query->orderBy($filters['sort'], $filters['dir'])->orderBy('id', $filters['dir'])
                ->paginate(25)->appends($filters)->through(fn (SupplierInvoice $invoice): array => [
                    ...$invoice->only(['id', 'supplier_id', 'supplier_invoice_no', 'invoice_date', 'currency_code', 'total_amount']),
                    'status' => $invoice->status->value,
                    'supplier' => $names[$invoice->supplier_id] ?? '',
                ]),
        ]);
    }

    public function store(SupplierInvoiceRequest $request, Clinic $clinic): RedirectResponse
    {
        $this->invoices->create($request->user(), $clinic, $request->validated());

        return back();
    }

    public function update(SupplierInvoiceRequest $request, Clinic $clinic, int $invoice): RedirectResponse
    {
        $this->invoices->update($request->user(), $clinic, $invoice, $request->validated());

        return back();
    }

    public function approve(Request $request, Clinic $clinic, int $invoice): RedirectResponse
    {
        $this->invoices->approve($request->user(), $clinic, $invoice);

        return back();
    }

    public function void(SupplierInvoiceRequest $request, Clinic $clinic, int $invoice): RedirectResponse
    {
        $this->invoices->void($request->user(), $clinic, $invoice, $request->validated('reason'));

        return back();
    }
}
