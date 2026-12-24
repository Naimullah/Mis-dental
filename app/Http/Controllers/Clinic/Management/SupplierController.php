<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Enums\SupplierStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\SupplierRequest;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\Supplier;
use App\Policies\SupplierPolicy;
use App\Services\Inventory\Suppliers;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class SupplierController extends Controller
{
    public function __construct(private Suppliers $suppliers, private SupplierPolicy $policy) {}

    public function index(Request $request, Clinic $clinic): Response
    {
        $actor = $request->user();
        $this->policy->authorize($actor, $clinic, 'view');
        $create = $this->policy->allows($actor, $clinic, 'create');
        $update = $this->policy->allows($actor, $clinic, 'update');
        $q = $request->query('q');
        $status = $request->query('status');
        $sort = $request->query('sort');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'status' => in_array($status, ['archived', ...array_column(SupplierStatus::cases(), 'value')], true) ? $status : 'all',
            'sort' => in_array($sort, ['supplier_code', 'legal_name', 'country_code', 'status'], true) ? $sort : 'legal_name',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
        ];

        $fields = ['id', 'supplier_code', 'legal_name', 'contact_name', 'country_code', 'status'];
        if ($update) {
            array_push($fields, 'phone_e164', 'email');
        }
        $query = Supplier::where('clinic_id', $clinic->id)->select([...$fields, 'deleted_at']);
        if ($filters['status'] === 'archived') {
            $query->onlyTrashed();
        } elseif ($filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match->whereRaw("lower(supplier_code) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("lower(legal_name) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("lower(contact_name) LIKE ? ESCAPE '!'", [$term]));
        }

        return Inertia::render('clinic/suppliers/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'abilities' => compact('create', 'update'),
            'filters' => $filters,
            'countries' => $create || $update ? DB::table('countries')->where('is_active', true)
                ->orderBy('english_name')->get(['iso2', 'english_name']) : [],
            'suppliers' => $query->orderBy($filters['sort'], $filters['dir'])->orderBy('id')
                ->paginate(25)->appends($filters)->through(fn (Supplier $supplier) => [
                    ...$supplier->only($fields),
                    'archived' => $supplier->trashed(),
                ]),
        ]);
    }

    public function store(SupplierRequest $request, Clinic $clinic): RedirectResponse
    {
        $this->suppliers->create($request->user(), $clinic, $request->validated());

        return back();
    }

    public function update(SupplierRequest $request, Clinic $clinic, int $supplier): RedirectResponse
    {
        $this->suppliers->update($request->user(), $clinic, $supplier, $request->validated());

        return back();
    }

    public function transition(Request $request, Clinic $clinic, int $supplier, string $action): RedirectResponse
    {
        $this->suppliers->transition($request->user(), $clinic, $supplier, $action);

        return back();
    }

    public function archive(Request $request, Clinic $clinic, int $supplier): RedirectResponse
    {
        $this->suppliers->archive($request->user(), $clinic, $supplier);

        return back();
    }

    public function restore(Request $request, Clinic $clinic, int $supplier): RedirectResponse
    {
        $this->suppliers->restore($request->user(), $clinic, $supplier);

        return back();
    }
}
