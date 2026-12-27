<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Enums\DentalLaboratoryStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\DentalLaboratoryRequest;
use App\Models\Clinics\Clinic;
use App\Models\Laboratory\DentalLaboratory;
use App\Policies\DentalLaboratoryPolicy;
use App\Services\Laboratory\DentalLaboratories;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class DentalLaboratoryController extends Controller
{
    public function __construct(private readonly DentalLaboratories $laboratories, private readonly DentalLaboratoryPolicy $policy) {}

    public function index(Request $request, Clinic $clinic): Response
    {
        $actor = $request->user();
        $this->policy->authorize($actor, $clinic, 'view');
        $create = $this->policy->allows($actor, $clinic, 'create');
        $update = $this->policy->allows($actor, $clinic, 'update');
        $q = $request->query('q');
        $status = $request->query('status');
        $country = $request->query('country');
        $sort = $request->query('sort');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'status' => in_array($status, ['archived', ...array_column(DentalLaboratoryStatus::cases(), 'value')], true) ? $status : 'all',
            'country' => is_string($country) && preg_match('/\A[A-Z]{2}\z/', $country) ? $country : '',
            'supplier' => (string) (filter_var($request->query('supplier'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: ''),
            'sort' => in_array($sort, ['code', 'name', 'country_code', 'status'], true) ? $sort : 'name',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
        ];

        $fields = ['id', 'code', 'name', 'supplier_id', 'country_code', 'contact_name', 'address_text', 'notes', 'status'];
        if ($update) {
            array_push($fields, 'phone_e164', 'email');
        }
        $query = DentalLaboratory::where('clinic_id', $clinic->id)->select([...$fields, 'deleted_at']);
        if ($filters['status'] === 'archived') {
            $query->onlyTrashed();
        } elseif ($filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }
        if ($filters['country'] !== '') {
            $query->where('country_code', $filters['country']);
        }
        if ($filters['supplier'] !== '') {
            $query->where('supplier_id', (int) $filters['supplier']);
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match->whereRaw("lower(code) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("lower(name) LIKE ? ESCAPE '!'", [$term]));
        }

        // Every supplier a laboratory here uses, plus the active ones a writer may newly choose.
        $used = DB::table('dental_laboratories')->where('clinic_id', $clinic->id)->whereNotNull('supplier_id')->select('supplier_id');
        $suppliers = DB::table('suppliers')->where('clinic_id', $clinic->id)
            ->where(function ($match) use ($used, $create, $update): void {
                $match->whereIn('id', $used);
                if ($create || $update) {
                    $match->orWhere(fn ($active) => $active->where('status', 'active')->whereNull('deleted_at'));
                }
            })
            ->orderBy('legal_name')->orderBy('id')->get(['id', 'legal_name', 'status', 'deleted_at'])
            ->map(fn (object $supplier): array => ['id' => (int) $supplier->id, 'name' => $supplier->legal_name,
                'selectable' => $supplier->status === 'active' && $supplier->deleted_at === null]);

        return Inertia::render('clinic/dental-laboratories/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'abilities' => compact('create', 'update'),
            'filters' => $filters,
            'suppliers' => $suppliers,
            'countries' => DB::table('countries')->orderBy('english_name')
                ->where(fn ($match) => $match->where('is_active', true)->orWhereIn('iso2',
                    DB::table('dental_laboratories')->where('clinic_id', $clinic->id)->select('country_code')))
                ->get(['iso2', 'english_name']),
            'laboratories' => $query->orderBy($filters['sort'], $filters['dir'])->orderBy('id')
                ->paginate(25)->appends($filters)->through(fn (DentalLaboratory $laboratory) => [
                    ...$laboratory->only($fields),
                    'archived' => $laboratory->trashed(),
                ]),
        ]);
    }

    public function store(DentalLaboratoryRequest $request, Clinic $clinic): RedirectResponse
    {
        $this->laboratories->create($request->user(), $clinic, $request->validated());

        return back();
    }

    public function update(DentalLaboratoryRequest $request, Clinic $clinic, int $laboratory): RedirectResponse
    {
        $this->laboratories->update($request->user(), $clinic, $laboratory, $request->validated());

        return back();
    }

    public function transition(Request $request, Clinic $clinic, int $laboratory, string $action): RedirectResponse
    {
        $this->laboratories->transition($request->user(), $clinic, $laboratory, $action);

        return back();
    }

    public function archive(Request $request, Clinic $clinic, int $laboratory): RedirectResponse
    {
        $this->laboratories->archive($request->user(), $clinic, $laboratory);

        return back();
    }

    public function restore(Request $request, Clinic $clinic, int $laboratory): RedirectResponse
    {
        $this->laboratories->restore($request->user(), $clinic, $laboratory);

        return back();
    }
}
