<?php

namespace App\Http\Controllers\Clinic\Finance;

use App\Http\Controllers\Controller;
use App\Http\Requests\JournalEntryRequest;
use App\Models\Clinics\Clinic;
use App\Models\Finance\JournalEntry;
use App\Policies\JournalEntryPolicy;
use App\Services\Finance\JournalEntries;
use App\Services\Finance\JournalLineRules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class JournalEntryController extends Controller
{
    public function __construct(private readonly JournalEntries $entries, private readonly JournalEntryPolicy $policy) {}

    public function index(Request $request, Clinic $clinic): Response
    {
        $actor = $request->user();
        $can = [];
        foreach (['view', 'create', 'update', 'post', 'reverse', 'view_lines'] as $action) {
            $can[$action] = ['branches' => $this->policy->branchIds($actor, $clinic, $action), 'whole' => $this->policy->wholeClinic($actor, $clinic, $action)];
        }
        $viewable = $can['view']['branches'];
        abort_unless($viewable !== [] || $can['view']['whole'], 403);

        $q = $request->query('q');
        $entity = $request->query('entity');
        $branch = $request->query('branch');
        $status = $request->query('status');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'entity' => is_string($entity) && ctype_digit($entity) ? (int) $entity : 0,
            'branch' => $branch === 'none' || (is_string($branch) && ctype_digit($branch)) ? $branch : 'all',
            'status' => in_array($status, ['draft', 'posted', 'reversed'], true) ? $status : 'all',
            'sort' => $request->query('sort') === 'journal_no' ? 'journal_no' : 'accounting_date',
            'dir' => $request->query('dir') === 'asc' ? 'asc' : 'desc',
        ];

        $query = JournalEntry::query()->where('clinic_id', $clinic->id)->where(function ($scope) use ($viewable, $can): void {
            $scope->whereIn('branch_id', $viewable);
            if ($can['view']['whole']) {
                $scope->orWhereNull('branch_id');
            }
        });
        if ($filters['entity'] !== 0) {
            $query->where('legal_entity_id', $filters['entity']);
        }
        if ($filters['branch'] === 'none') {
            $query->whereNull('branch_id');
        } elseif ($filters['branch'] !== 'all') {
            $query->where('branch_id', (int) $filters['branch']);
        }
        if ($filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($search) => $search->whereRaw("lower(journal_no) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("lower(coalesce(description, '')) LIKE ? ESCAPE '!'", [$term]));
        }

        $lines = JournalLineRules::available();
        if ($lines && $can['view']['whole']) {
            // A branchless header can still have lines belonging to specific branches.
            $query->whereNotExists(fn ($sub) => $sub->from('journal_entry_lines as l')
                ->whereColumn('l.clinic_id', 'journal_entries.clinic_id')->whereColumn('l.journal_entry_id', 'journal_entries.id')
                ->whereNotNull('l.branch_id')->whereNotIn('l.branch_id', $viewable));
        }
        $rows = $query->orderBy($filters['sort'], $filters['dir'])->orderByDesc('id')->paginate(20)->withQueryString();
        $unassigned = $rows->getCollection()->whereNull('branch_id')->pluck('id');
        $lineBranches = [];
        if ($lines && $unassigned->isNotEmpty()) {
            foreach (DB::table('journal_entry_lines')->where('clinic_id', $clinic->id)
                ->whereIn('journal_entry_id', $unassigned)->whereIn('branch_id', $viewable)
                ->distinct()->get(['journal_entry_id', 'branch_id']) as $row) {
                $lineBranches[$row->journal_entry_id][] = (int) $row->branch_id;
            }
        }
        $may = fn (string $action, JournalEntry $entry): bool => $entry->branch_id === null
            ? $can[$action]['whole'] && array_diff($lineBranches[$entry->id] ?? [], $can[$action]['branches']) === []
            : in_array($entry->branch_id, $can[$action]['branches'], true);
        $rows->through(fn (JournalEntry $entry): array => [
            ...$entry->only(['id', 'legal_entity_id', 'branch_id', 'journal_no', 'accounting_date', 'currency_code', 'description']),
            'status' => $entry->status->value,
            'can_update' => $may('update', $entry),
            'can_post' => $may('post', $entry),
            'can_reverse' => $may('reverse', $entry),
            'can_lines' => $lines && $may('view_lines', $entry),
        ]);

        $named = array_unique([...$viewable, ...$can['create']['branches'], ...$can['update']['branches']]);

        return Inertia::render('clinic/journal-entries/index', [
            'clinic' => $clinic->only(['id', 'name']), 'filters' => $filters, 'entries' => $rows,
            'access' => ['create' => $can['create'], 'update' => $can['update'], 'viewWhole' => $can['view']['whole']],
            'entities' => DB::table('clinic_legal_entities')->where('clinic_id', $clinic->id)->orderBy('legal_name')
                ->get(['id', 'legal_name', 'registration_status']),
            'branches' => DB::table('clinic_branches')->where('clinic_id', $clinic->id)->whereIn('id', $named)
                ->orderByDesc('is_main_branch')->orderBy('name')->get(['id', 'name', 'legal_entity_id', 'currency_code']),
            'currencies' => DB::table('currencies')->where('is_active', true)->orderBy('code')->pluck('code'),
            'defaultCurrency' => DB::table('clinic_branches')->where('clinic_id', $clinic->id)->whereIn('id', $named)
                ->orderByDesc('is_main_branch')->orderBy('id')->value('currency_code'),
        ]);
    }

    public function store(JournalEntryRequest $request, Clinic $clinic): RedirectResponse
    {
        $this->entries->create($request->user(), $clinic, $request->validated());

        return back();
    }

    public function update(JournalEntryRequest $request, Clinic $clinic, int $entry): RedirectResponse
    {
        $this->entries->update($request->user(), $clinic, $entry, $request->validated());

        return back();
    }

    public function voidDraft(Request $request, Clinic $clinic, int $entry): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $this->entries->voidDraft($request->user(), $clinic, $entry, $data['reason']);

        return back();
    }

    public function post(Request $request, Clinic $clinic, int $entry): RedirectResponse
    {
        $this->entries->post($request->user(), $clinic, $entry);

        return back();
    }

    public function reverse(Request $request, Clinic $clinic, int $entry): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500'], 'accounting_date' => ['required', 'date_format:Y-m-d']]);
        $this->entries->reverse($request->user(), $clinic, $entry, $data['accounting_date'], $data['reason']);

        return back();
    }
}
