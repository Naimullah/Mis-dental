<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Enums\LaboratoryInvoiceStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\LaboratoryInvoiceRequest;
use App\Models\Clinics\Clinic;
use App\Models\Laboratory\LaboratoryInvoice;
use App\Policies\LaboratoryInvoiceItemPolicy;
use App\Policies\LaboratoryInvoicePolicy;
use App\Policies\LaboratoryPaymentPolicy;
use App\Services\Laboratory\LaboratoryInvoices;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class LaboratoryInvoiceController extends Controller
{
    public function __construct(private readonly LaboratoryInvoices $invoices, private readonly LaboratoryInvoicePolicy $policy) {}

    public function index(Request $request, Clinic $clinic): Response
    {
        $actor = $request->user();
        $this->policy->authorize($actor, $clinic, 'view');
        $abilities = [];
        foreach (['create', 'update', 'approve', 'void'] as $action) {
            $abilities[$action] = $this->policy->allows($actor, $clinic, $action);
        }
        $abilities['lines'] = app(LaboratoryInvoiceItemPolicy::class)->allows($actor, $clinic, 'view');
        $abilities['payments'] = (bool) app(LaboratoryPaymentPolicy::class)->accounts($actor, $clinic)['view'];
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
            'laboratory' => (string) (filter_var($request->query('laboratory'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: ''),
            'status' => in_array($status, array_column(LaboratoryInvoiceStatus::cases(), 'value'), true) ? $status : 'all',
            'currency' => is_string($currency) && preg_match('/\A[A-Z]{3}\z/', $currency) ? $currency : '',
            'from' => $date('from'),
            'to' => $date('to'),
            'sort' => in_array($sort, ['issued_on', 'invoice_no', 'total_amount', 'status'], true) ? $sort : 'issued_on',
            'dir' => $request->query('dir') === 'asc' ? 'asc' : 'desc',
        ];

        $query = LaboratoryInvoice::where('clinic_id', $clinic->id);
        foreach (['laboratory' => 'laboratory_id', 'currency' => 'currency_code'] as $filter => $column) {
            if ($filters[$filter] !== '') {
                $query->where($column, $filters[$filter]);
            }
        }
        if ($filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }
        if ($filters['from'] !== '') {
            $query->where('issued_on', '>=', $filters['from']);
        }
        if ($filters['to'] !== '') {
            $query->where('issued_on', '<=', $filters['to']);
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("lower(invoice_no) LIKE ? ESCAPE '!'", [$term]);
        }

        // Archived laboratories stay readable and filterable, but cannot be chosen.
        $laboratories = DB::table('dental_laboratories')->where('clinic_id', $clinic->id)->orderBy('name')->orderBy('id')
            ->get(['id', 'name', 'deleted_at'])
            ->map(fn (object $row): array => ['id' => (int) $row->id, 'name' => $row->name, 'selectable' => $row->deleted_at === null]);
        $names = $laboratories->pluck('name', 'id');

        return Inertia::render('clinic/laboratory-invoices/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'abilities' => $abilities,
            'filters' => $filters,
            'today' => $this->invoices->today($clinic),
            'laboratories' => $laboratories,
            'currencies' => DB::table('currencies')->orderBy('code')
                ->where(fn ($match) => $match->where('is_active', true)->orWhereIn('code',
                    DB::table('laboratory_invoices')->where('clinic_id', $clinic->id)->select('currency_code')))
                ->get(['code', 'minor_units', 'is_active'])
                ->map(fn (object $row): array => ['code' => $row->code, 'minor_units' => (int) $row->minor_units, 'selectable' => (bool) $row->is_active]),
            'invoices' => $query->orderBy($filters['sort'], $filters['dir'])->orderBy('id', $filters['dir'])
                ->paginate(25)->appends($filters)->through(fn (LaboratoryInvoice $invoice): array => [
                    ...$invoice->only(['id', 'laboratory_id', 'invoice_no', 'issued_on', 'currency_code', 'total_amount']),
                    'status' => $invoice->status->value,
                    'laboratory' => $names[$invoice->laboratory_id] ?? '',
                ]),
        ]);
    }

    public function store(LaboratoryInvoiceRequest $request, Clinic $clinic): RedirectResponse
    {
        $this->invoices->create($request->user(), $clinic, $request->validated());

        return back();
    }

    public function update(LaboratoryInvoiceRequest $request, Clinic $clinic, int $invoice): RedirectResponse
    {
        $this->invoices->update($request->user(), $clinic, $invoice, $request->validated());

        return back();
    }

    public function approve(Request $request, Clinic $clinic, int $invoice): RedirectResponse
    {
        $this->invoices->approve($request->user(), $clinic, $invoice);

        return back();
    }

    public function void(LaboratoryInvoiceRequest $request, Clinic $clinic, int $invoice): RedirectResponse
    {
        $this->invoices->void($request->user(), $clinic, $invoice, $request->validated('reason'));

        return back();
    }
}
