<?php

namespace App\Http\Controllers\Clinic\Finance;

use App\Enums\InvoiceStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\InvoiceRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Finance\Invoice;
use App\Policies\DiscountPolicy;
use App\Policies\InvoiceItemPolicy;
use App\Policies\InvoiceItemToothPolicy;
use App\Policies\InvoicePolicy;
use App\Services\Finance\DiscountService;
use App\Services\Finance\InvoiceItemService;
use App\Services\Finance\InvoiceItemToothService;
use App\Services\Finance\InvoiceService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class InvoiceController extends Controller
{
    /** Columns of the list. Notes leave only with one invoice, never the list. */
    private const COLUMNS = ['invoices.id', 'invoices.patient_id', 'invoices.invoice_no', 'invoices.issue_date', 'invoices.due_date',
        'invoices.currency_code', 'invoices.status', 'invoices.grand_total_snapshot'];

    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly InvoicePolicy $policy,
        private readonly InvoiceItemService $items,
        private readonly InvoiceItemPolicy $itemPolicy,
        private readonly InvoiceItemToothService $teeth,
        private readonly InvoiceItemToothPolicy $toothPolicy,
        private readonly DiscountService $discounts,
        private readonly DiscountPolicy $discountPolicy,
    ) {}

    /**
     * JSON for API calls; the Inertia page for the browser, which also takes the open invoice and the patient lookup of
     * the create form. Search covers the invoice number and the patient's number or name, never the notes.
     */
    public function index(Request $request, string $clinic, ClinicBranch $branch): JsonResponse|Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => [Rule::in(['all', ...InvoiceStatus::values()])],
            'currency_code' => ['nullable', 'string', 'regex:/\A[A-Z]{3}\z/'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'sort' => [Rule::in(['id', 'invoice_no', 'issue_date', 'due_date', 'status'])],
            'dir' => [Rule::in(['asc', 'desc'])],
            'per_page' => ['integer', Rule::in([10, 25, 50, 100])],
            'page' => ['integer', 'min:1'],
            'invoice' => ['nullable', 'integer', 'min:1'],
            'patient_q' => ['nullable', 'string', 'max:100'],
            'items_q' => ['nullable', 'string', 'max:100'],
            'items_page' => ['integer', 'min:1'],
        ]);
        $selected = (int) ($filters['invoice'] ?? 0);
        $patientTerm = trim((string) ($filters['patient_q'] ?? ''));
        $itemsTerm = trim((string) ($filters['items_q'] ?? ''));
        unset($filters['invoice'], $filters['patient_q'], $filters['items_q'], $filters['items_page']);
        $query = $this->invoices->visible($request->user(), $branch)->with('patient:id,patient_no,first_name,last_name');
        $this->filter($query, $filters);

        $page = $query->orderBy('invoices.'.($filters['sort'] ?? 'id'), $filters['dir'] ?? 'desc')->orderByDesc('invoices.id')
            ->paginate($filters['per_page'] ?? 25, self::COLUMNS)->appends($filters);

        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($page)->header('Cache-Control', 'private, no-store');
        }

        $abilities = $this->policy->abilities($request->user(), $branch);
        $record = $selected > 0 ? $this->detail($request, $branch, $selected) : null;

        return Inertia::render('clinic/invoices/index', [
            'branch' => ['id' => $branch->getKey(), 'name' => $branch->name, 'currency_code' => $branch->currency_code],
            'invoices' => $page,
            'filters' => $filters,
            'statuses' => InvoiceStatus::values(),
            'currencies' => DB::table('currencies')->where('is_active', true)->orderBy('code')->pluck('code'),
            'minorUnits' => DB::table('currencies')->pluck('minor_units', 'code'),
            'selected' => $record,
            ...$this->lineProps($request, $branch, $record, $itemsTerm),
            ...$this->discountProps($request, $branch, $record),
            'patients' => $abilities['create'] ? $this->invoices->billablePatients($request->user(), $branch, $patientTerm) : [],
            'patientQuery' => $patientTerm,
            'canCreate' => $abilities['create'] && $this->invoices->openable($branch),
            'abilities' => $abilities,
            'base' => route('clinic.invoices.index', [$branch->clinic_id, $branch->getKey()], false),
        ]);
    }

    /**
     * The open invoice's lines and the choices for changing them. Lines stay null without the line view permission;
     * procedures and tax codes are sent only for a draft the user may change.
     *
     * @return array<string, mixed>
     */
    private function lineProps(Request $request, ClinicBranch $branch, ?Invoice $invoice, string $term): array
    {
        $user = $request->user();
        $can = $this->itemPolicy->abilities($user, $branch);
        $props = ['lineAbilities' => $can, 'lines' => null, 'lineQuery' => $term, 'procedures' => [], 'taxCodes' => [],
            'toothAbilities' => $this->toothPolicy->abilities($user, $branch), 'toothOptions' => []];
        if ($invoice === null || ! $can['view']) {
            return $props;
        }
        $id = (int) $invoice->getKey();
        $query = $this->items->visible($user, $branch, $id)->with('taxCode:id,code,rate_percent');
        if ($term !== '') {
            $query->whereRaw("description_snapshot LIKE ? ESCAPE '!'", ['%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%']);
        }
        $props['lines'] = $query->orderBy('id')->paginate(10, ['id', 'clinic_id', 'invoice_id', 'procedure_id', 'description_snapshot', 'quantity',
            'unit_price_snapshot', 'line_discount_snapshot', 'tax_code_id', 'tax_amount_snapshot', 'line_total_snapshot'], 'items_page');
        if ($props['toothAbilities']['view']) {
            $this->teeth->attach($props['lines']->getCollection());
        }
        if ($invoice->status === InvoiceStatus::Draft && ($can['create'] || $can['update'])) {
            $props['taxCodes'] = $this->items->taxCodeOptions($user, $branch, $id);
            $props['procedures'] = $can['create'] ? $this->items->billableProcedures($user, $branch, $id) : [];
            if ($props['toothAbilities']['create'] || $props['toothAbilities']['update']) {
                $props['toothOptions'] = $this->teeth->options((int) $invoice->clinic_id);
            }
        }

        return $props;
    }

    /**
     * The open invoice's discounts, or null without the discount view permission. The lock on lines is sent to
     * everyone who sees the invoice; it says nothing about the discount itself.
     *
     * @return array<string, mixed>
     */
    private function discountProps(Request $request, ClinicBranch $branch, ?Invoice $invoice): array
    {
        $user = $request->user();
        $can = $this->discountPolicy->abilities($user, $branch);
        $id = (int) $invoice?->getKey();
        $discounts = null;
        if ($invoice !== null && $can['view'] && Schema::hasTable('discounts')) {
            $discounts = $this->discounts->visible($user, $branch, $id)->orderByDesc('id')->limit(20)->get()->makeVisible('reason')
                ->map(fn ($discount) => [...$discount->toArray(), 'own' => $discount->requested_by === (int) $user->getKey()])->all();
        }

        return ['discounts' => $discounts, 'discountAbilities' => $can, 'linesLocked' => $invoice !== null && $this->items->discountLocked($id)];
    }

    /** One invoice with its notes and history, void reason included, for those who may view invoices here. */
    public function show(Request $request, string $clinic, ClinicBranch $branch, int $invoice): JsonResponse
    {
        abort_if($request->query() !== [], 422);

        return response()->json($this->detail($request, $branch, $invoice))->header('Cache-Control', 'private, no-store');
    }

    private function detail(Request $request, ClinicBranch $branch, int $invoice): Invoice
    {
        $record = $this->invoices->visible($request->user(), $branch)
            ->with(['patient:id,patient_no,first_name,last_name', 'events'])->findOrFail($invoice);
        $record->makeVisible('notes');
        $record->events->each->makeVisible('reason');

        return $record;
    }

    public function store(InvoiceRequest $request, string $clinic, ClinicBranch $branch): RedirectResponse
    {
        $this->invoices->create($request->user(), $branch, $request->validated());

        return back(303);
    }

    public function update(InvoiceRequest $request, string $clinic, ClinicBranch $branch, int $invoice): RedirectResponse
    {
        $this->invoices->update($request->user(), $branch, $invoice, $request->validated());

        return back(303);
    }

    public function issue(InvoiceRequest $request, string $clinic, ClinicBranch $branch, int $invoice): RedirectResponse
    {
        $this->invoices->issue($request->user(), $branch, $invoice);

        return back(303);
    }

    public function void(InvoiceRequest $request, string $clinic, ClinicBranch $branch, int $invoice): RedirectResponse
    {
        $this->invoices->void($request->user(), $branch, $invoice, (string) $request->validated('reason'));

        return back(303);
    }

    /**
     * @param  Builder<Invoice>  $query
     * @param  array<string, mixed>  $filters
     */
    private function filter(Builder $query, array $filters): void
    {
        $status = $filters['status'] ?? 'all';
        if ($status !== 'all') {
            $query->where('invoices.status', $status);
        }
        if (($filters['currency_code'] ?? null) !== null) {
            $query->where('invoices.currency_code', $filters['currency_code']);
        }
        if (($filters['from'] ?? null) !== null) {
            $query->where('invoices.issue_date', '>=', $filters['from']);
        }
        if (($filters['to'] ?? null) !== null) {
            $query->where('invoices.issue_date', '<=', $filters['to']);
        }
        $term = trim((string) ($filters['q'] ?? ''));
        if ($term === '') {
            return;
        }
        $like = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $query->where(function (Builder $search) use ($like): void {
            $search->whereRaw("invoices.invoice_no LIKE ? ESCAPE '!'", [$like])
                ->orWhereHas('patient', fn (Builder $patient) => $patient->whereRaw(
                    "(patient_no LIKE ? ESCAPE '!' OR (first_name || ' ' || COALESCE(last_name, '')) LIKE ? ESCAPE '!')", [$like, $like]));
        });
    }
}
