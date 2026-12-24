<?php

namespace App\Http\Controllers\Clinic\Finance;

use App\Enums\InvoiceStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\InvoiceItemRequest;
use App\Models\Branches\ClinicBranch;
use App\Policies\InvoiceItemToothPolicy;
use App\Services\Finance\InvoiceItemService;
use App\Services\Finance\InvoiceItemToothService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Lines of one invoice. The list is JSON; the screen shows lines inside the invoice on the Invoices page. */
final class InvoiceItemController extends Controller
{
    public function __construct(
        private readonly InvoiceItemService $items,
        private readonly InvoiceItemToothService $teeth,
        private readonly InvoiceItemToothPolicy $toothPolicy,
    ) {}

    public function index(Request $request, string $clinic, ClinicBranch $branch, int $invoice): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'sort' => [Rule::in(['id', 'description_snapshot', 'line_total_snapshot'])],
            'dir' => [Rule::in(['asc', 'desc'])],
            'per_page' => ['integer', Rule::in([10, 25, 50, 100])],
            'page' => ['integer', 'min:1'],
        ]);
        $query = $this->items->visible($request->user(), $branch, $invoice);
        $term = trim((string) ($filters['q'] ?? ''));
        if ($term !== '') {
            $query->whereRaw("description_snapshot LIKE ? ESCAPE '!'", ['%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%']);
        }
        $page = $query->orderBy($filters['sort'] ?? 'id', $filters['dir'] ?? 'asc')->orderBy('id')
            ->paginate($filters['per_page'] ?? 25)->appends($filters);
        if ($this->toothPolicy->abilities($request->user(), $branch)['view']) {
            $this->teeth->attach($page->getCollection());
        }

        return response()->json($page)->header('Cache-Control', 'private, no-store');
    }

    /** The teeth of one line, with whether they may change and the catalog to choose from. */
    public function teeth(Request $request, string $clinic, ClinicBranch $branch, int $invoice, int $item): JsonResponse
    {
        abort_if($request->query() !== [], 422);
        $this->toothPolicy->authorize($request->user(), $branch);
        $line = $this->items->visible($request->user(), $branch, $invoice)->with('invoice:id,status')->findOrFail($item);
        $this->teeth->attach(collect([$line]));
        $can = $this->toothPolicy->abilities($request->user(), $branch);
        $editable = $line->procedure_id === null && $line->invoice->status === InvoiceStatus::Draft && ($can['create'] || $can['update']);

        return response()->json([
            'tooth_ids' => $line->getAttribute('tooth_ids'), 'tooth_codes' => $line->getAttribute('tooth_codes'), 'editable' => $editable,
            'options' => $editable ? $this->teeth->options((int) $line->clinic_id) : [],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function setTeeth(InvoiceItemRequest $request, string $clinic, ClinicBranch $branch, int $invoice, int $item): RedirectResponse
    {
        $this->items->setTeeth($request->user(), $branch, $invoice, $item, $request->validated('tooth_ids'));

        return back(303);
    }

    public function store(InvoiceItemRequest $request, string $clinic, ClinicBranch $branch, int $invoice): RedirectResponse
    {
        $this->items->create($request->user(), $branch, $invoice, $request->validated());

        return back(303);
    }

    public function update(InvoiceItemRequest $request, string $clinic, ClinicBranch $branch, int $invoice, int $item): RedirectResponse
    {
        $this->items->update($request->user(), $branch, $invoice, $item, $request->validated());

        return back(303);
    }

    public function remove(InvoiceItemRequest $request, string $clinic, ClinicBranch $branch, int $invoice, int $item): RedirectResponse
    {
        $this->items->remove($request->user(), $branch, $invoice, $item);

        return back(303);
    }
}
