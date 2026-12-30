<?php

namespace App\Http\Controllers\Clinic\Finance;

use App\Http\Controllers\Controller;
use App\Http\Requests\JournalEntryLineRequest;
use App\Models\Clinics\Clinic;
use App\Models\Finance\JournalEntry;
use App\Models\Finance\JournalEntryLine;
use App\Policies\JournalEntryPolicy;
use App\Services\Finance\JournalEntryLines;
use App\Services\Finance\JournalLineRules;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class JournalEntryLineController extends Controller
{
    public function __construct(private readonly JournalEntryLines $lines, private readonly JournalEntryPolicy $policy) {}

    public function index(Request $request, Clinic $clinic, int $entry): Response
    {
        abort_unless(JournalLineRules::available(), 404);
        $actor = $request->user();
        $header = JournalEntry::query()->where('clinic_id', $clinic->id)->findOrFail($entry);
        $may = fn (string $action): bool => $this->policy->allowsEntry($actor, $clinic, $header, $action);
        abort_unless($may('view_lines'), 403);
        $visible = $header->branch_id === null ? $this->policy->branchIds($actor, $clinic, 'view_lines') : [$header->branch_id];

        $q = $request->query('q');
        $q = is_string($q) ? mb_substr(trim($q), 0, 100) : '';
        $allLines = JournalEntryLine::query()->where(['clinic_id' => $clinic->id, 'journal_entry_id' => $header->id])
            ->where(fn ($query) => $query->whereIn('branch_id', $visible)
                ->when($header->branch_id === null, fn ($query) => $query->orWhereNull('branch_id')));
        $query = clone $allLines;
        if ($q !== '') {
            $term = '%'.strtr(mb_strtolower($q), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($search) => $search->whereRaw("lower(coalesce(description, '')) LIKE ? ESCAPE '!'", [$term])
                ->orWhereIn('account_id', DB::table('chart_of_accounts')->select('id')->where('clinic_id', $clinic->id)
                    ->where(fn ($account) => $account->whereRaw("lower(code) LIKE ? ESCAPE '!'", [$term])
                        ->orWhereRaw("lower(name) LIKE ? ESCAPE '!'", [$term]))));
        }

        // Totals are of the whole entry, whatever is searched.
        $debit = BigDecimal::zero()->toScale(4);
        $credit = BigDecimal::zero()->toScale(4);
        $count = 0;
        foreach ($allLines->get(['debit', 'credit']) as $line) {
            $debit = $debit->plus($line->debit);
            $credit = $credit->plus($line->credit);
            $count++;
        }

        // Names only: a financial account's identifier never leaves its own service.
        $accounts = DB::table('chart_of_accounts')->where('clinic_id', $clinic->id)->orderBy('code')->get(['id', 'code', 'name', 'is_active', 'deleted_at', 'parent_id']);
        $parents = $accounts->whereNull('deleted_at')->pluck('parent_id')->filter()->flip();
        $branches = DB::table('clinic_branches')->where('clinic_id', $clinic->id)->where('legal_entity_id', $header->legal_entity_id)
            ->whereIn('id', $visible)
            ->orderByDesc('is_main_branch')->orderBy('name')->get(['id', 'name']);
        $money = DB::table('financial_accounts')->where('clinic_id', $clinic->id)->where('legal_entity_id', $header->legal_entity_id)
            ->where(fn ($query) => $query->whereNull('branch_id')->orWhereIn('branch_id', $branches->pluck('id')))
            ->where('currency_code', $header->currency_code)->orderBy('code')->get(['id', 'code', 'account_name', 'branch_id', 'is_active', 'deleted_at']);
        $names = $accounts->keyBy('id');
        $moneyNames = $money->keyBy('id');
        $branchNames = $branches->pluck('name', 'id');

        $rows = $query->orderBy('id')->paginate(20)->withQueryString()->through(fn (JournalEntryLine $line): array => [
            ...$line->only(['id', 'account_id', 'financial_account_id', 'branch_id', 'debit', 'credit', 'description']),
            'account' => ($account = $names->get($line->account_id)) === null ? null : $account->code.' '.$account->name,
            'financial_account' => ($held = $moneyNames->get($line->financial_account_id)) === null ? null : $held->code.' '.$held->account_name,
            'branch' => $line->branch_id === null ? null : $branchNames->get($line->branch_id),
        ]);
        $draft = $header->status->value === 'draft';

        return Inertia::render('clinic/journal-entries/lines', [
            'clinic' => $clinic->only(['id', 'name']),
            'entry' => [
                ...$header->only(['id', 'journal_no', 'accounting_date', 'currency_code', 'branch_id', 'description']),
                'status' => $header->status->value,
                'legal_entity' => DB::table('clinic_legal_entities')->where('clinic_id', $clinic->id)->where('id', $header->legal_entity_id)->value('legal_name'),
            ],
            'filters' => ['q' => $q], 'lines' => $rows,
            'totals' => ['debit' => (string) $debit, 'credit' => (string) $credit, 'difference' => (string) $debit->minus($credit)->abs(), 'count' => $count],
            'accounts' => $accounts->filter(fn (object $row): bool => $row->is_active && $row->deleted_at === null && ! $parents->has($row->id))
                ->map(fn (object $row): array => ['id' => $row->id, 'label' => $row->code.' '.$row->name])->values(),
            'financialAccounts' => $money->filter(fn (object $row): bool => $row->is_active && $row->deleted_at === null)
                ->map(fn (object $row): array => ['id' => $row->id, 'label' => $row->code.' '.$row->account_name, 'branch_id' => $row->branch_id])->values(),
            'branches' => $branches,
            'can' => [
                'create' => $draft && $may('create_lines'), 'update' => $draft && $may('update_lines'), 'post' => $draft && $may('post'),
            ],
        ]);
    }

    public function store(JournalEntryLineRequest $request, Clinic $clinic, int $entry): RedirectResponse
    {
        $this->lines->create($request->user(), $clinic, $entry, $request->validated());

        return back();
    }

    public function update(JournalEntryLineRequest $request, Clinic $clinic, int $entry, int $line): RedirectResponse
    {
        $this->lines->update($request->user(), $clinic, $entry, $line, $request->validated());

        return back();
    }

    public function destroy(Request $request, Clinic $clinic, int $entry, int $line): RedirectResponse
    {
        $this->lines->remove($request->user(), $clinic, $entry, $line);

        return back();
    }
}
