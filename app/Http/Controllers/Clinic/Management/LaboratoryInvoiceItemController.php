<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Http\Controllers\Controller;
use App\Http\Requests\LaboratoryInvoiceItemRequest;
use App\Models\Clinics\Clinic;
use App\Models\Laboratory\LaboratoryInvoice;
use App\Models\Laboratory\LaboratoryInvoiceItem;
use App\Policies\LaboratoryInvoiceItemPolicy;
use App\Services\Laboratory\LaboratoryInvoiceItems;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Bills are clinic-wide while cases belong to branches: a case is shown here by its number, work type and branch only,
 * never by its patient.
 */
final class LaboratoryInvoiceItemController extends Controller
{
    public function __construct(private readonly LaboratoryInvoiceItems $items, private readonly LaboratoryInvoiceItemPolicy $policy) {}

    public function index(Request $request, Clinic $clinic, int $invoice): Response
    {
        $actor = $request->user();
        $this->policy->authorize($actor, $clinic, 'view');
        $bill = LaboratoryInvoice::where('clinic_id', $clinic->id)->findOrFail($invoice);
        $q = $request->query('q');
        $filters = ['q' => is_string($q) ? mb_substr(trim($q), 0, 40) : ''];

        $query = LaboratoryInvoiceItem::query()->where('laboratory_invoice_items.clinic_id', $clinic->id)
            ->where('laboratory_invoice_items.laboratory_invoice_id', $bill->id)
            ->join('laboratory_cases as c', fn ($join) => $join->on('c.clinic_id', '=', 'laboratory_invoice_items.clinic_id')
                ->on('c.id', '=', 'laboratory_invoice_items.case_id'))
            ->join('clinic_branches as b', fn ($join) => $join->on('b.clinic_id', '=', 'c.clinic_id')->on('b.id', '=', 'c.branch_id'));
        if ($filters['q'] !== '') {
            $like = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("lower(c.case_no) LIKE ? ESCAPE '!'", [$like]);
        }
        // Cases charged on any other bill that still stands.
        $elsewhere = DB::table('laboratory_invoice_items as i')
            ->join('laboratory_invoices as v', fn ($join) => $join->on('v.clinic_id', '=', 'i.clinic_id')->on('v.id', '=', 'i.laboratory_invoice_id'))
            ->where('i.clinic_id', $clinic->id)->where('v.id', '!=', $bill->id)->where('v.status', '!=', 'void')
            ->distinct()->pluck('i.case_id')->map(fn (mixed $id): int => (int) $id)->flip();

        $page = $query->orderBy('laboratory_invoice_items.id')
            ->paginate(25, ['laboratory_invoice_items.*', 'c.case_no', 'c.work_type', 'b.name as branch_name'])
            ->appends($filters);
        $page->through(fn (LaboratoryInvoiceItem $item): array => [
            ...$item->only(['id', 'case_id', 'description', 'quantity', 'unit_cost', 'line_total']),
            'case_no' => $item->getAttribute('case_no'), 'work_type' => $item->getAttribute('work_type'),
            'branch' => $item->getAttribute('branch_name'), 'billed_elsewhere' => $elsewhere->has($item->case_id),
        ]);

        $draft = $bill->status->value === 'draft';
        $create = $draft && $this->policy->allows($actor, $clinic, 'create');
        $update = $draft && $this->policy->allows($actor, $clinic, 'update');
        $cases = ! $create && ! $update ? collect() : DB::table('laboratory_cases as c')
            ->join('clinic_branches as b', fn ($join) => $join->on('b.clinic_id', '=', 'c.clinic_id')->on('b.id', '=', 'c.branch_id'))
            ->where(['c.clinic_id' => $clinic->id, 'c.laboratory_id' => $bill->laboratory_id])->whereNotNull('c.sent_at')
            ->orderByDesc('c.sent_at')->orderByDesc('c.id')
            ->get(['c.id', 'c.case_no', 'c.work_type', 'b.name as branch'])
            ->map(fn (object $row): array => ['id' => (int) $row->id, 'case_no' => $row->case_no, 'work_type' => $row->work_type,
                'branch' => $row->branch, 'billed_elsewhere' => $elsewhere->has((int) $row->id)]);

        $currency = DB::table('currencies')->where('code', $bill->currency_code)->value('minor_units');

        return Inertia::render('clinic/laboratory-invoices/items', [
            'clinic' => $clinic->only(['id', 'name']),
            'invoice' => [
                ...$bill->only(['id', 'invoice_no', 'currency_code', 'total_amount']),
                'status' => $bill->status->value,
                'laboratory' => DB::table('dental_laboratories')->where(['id' => $bill->laboratory_id, 'clinic_id' => $clinic->id])->value('name'),
                'minor_units' => (int) $currency,
                'lines_total' => (string) $this->items->total($bill),
            ],
            'filters' => $filters,
            'items' => $page,
            'cases' => $cases,
            'abilities' => ['create' => $create, 'update' => $update],
        ]);
    }

    public function store(LaboratoryInvoiceItemRequest $request, Clinic $clinic, int $invoice): RedirectResponse
    {
        $this->items->create($request->user(), $clinic, $invoice, $request->validated());

        return back(303);
    }

    public function update(LaboratoryInvoiceItemRequest $request, Clinic $clinic, int $invoice, int $item): RedirectResponse
    {
        $this->items->update($request->user(), $clinic, $invoice, $item, $request->validated());

        return back(303);
    }

    public function destroy(Request $request, Clinic $clinic, int $invoice, int $item): RedirectResponse
    {
        $this->items->remove($request->user(), $clinic, $invoice, $item);

        return back(303);
    }
}
