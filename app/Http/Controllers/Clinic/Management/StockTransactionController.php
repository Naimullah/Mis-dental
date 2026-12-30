<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Http\Controllers\Controller;
use App\Http\Requests\StockTransactionRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\StockTransaction;
use App\Policies\StockTransactionLinePolicy;
use App\Services\Inventory\StockTransactions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class StockTransactionController extends Controller
{
    public function __construct(private readonly StockTransactions $transactions) {}

    public function index(Request $request, Clinic $clinic, ClinicBranch $branch): Response
    {
        [$query, $abilities] = $this->transactions->listing($request->user(), $clinic, $branch);
        $q = $request->query('q');
        $sort = $request->query('sort');
        $status = $request->query('status');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'status' => in_array($status, ['draft', 'posted'], true) ? $status : 'all',
            'sort' => in_array($sort, ['transaction_no', 'posted_at'], true) ? $sort : 'id',
            'dir' => $request->query('dir') === 'asc' ? 'asc' : 'desc',
        ];
        if ($filters['status'] === 'posted') {
            $query->whereNotNull('posted_at');
        } elseif ($filters['status'] === 'draft') {
            $query->whereNull('posted_at');
        }
        if ($filters['q'] !== '') {
            $term = strtr(mb_strtoupper($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']);
            $query->whereRaw("transaction_no LIKE ? ESCAPE '!'", ['%'.$term.'%']);
        }
        $query->orderBy($filters['sort'], $filters['dir']);
        if ($filters['sort'] !== 'id') {
            $query->orderByDesc('id');
        }

        $movement = app(StockTransactionLinePolicy::class)->abilities($request->user(), $branch->clinic, $branch);

        return Inertia::render('clinic/stock-transactions/index', [
            'movement' => $movement,
            'clinic' => $clinic->only('id', 'name'), 'branch' => $branch->only('id', 'name'),
            'abilities' => $abilities,
            'filters' => $filters,
            'transactions' => $query->addSelect(['stock_transactions.*', 'reversed_by' => StockTransaction::select('id')->from('stock_transactions as rev')
                ->whereColumn('rev.reversal_of_id', 'stock_transactions.id')->where('rev.clinic_id', $clinic->id)->where('rev.branch_id', $branch->id)
                ->whereNotNull('rev.posted_at')->limit(1)])->paginate(25)->appends($filters)->through(fn (StockTransaction $row) => [
                    'reversed_by' => $row->getAttribute('reversed_by'),
                    'id' => $row->id, 'transaction_no' => $row->transaction_no, 'transaction_type' => $row->transaction_type->value,
                    'posted_at' => $row->posted_at?->utc()->toIso8601String(), 'posted_by' => $row->posted_by,
                ]),
        ]);
    }

    public function store(StockTransactionRequest $request, Clinic $clinic, ClinicBranch $branch): RedirectResponse
    {
        $this->transactions->save($request->user(), $clinic, $branch, $request->validated('transaction_no'));

        return back();
    }

    public function update(StockTransactionRequest $request, Clinic $clinic, ClinicBranch $branch, int $transaction): RedirectResponse
    {
        $this->transactions->save($request->user(), $clinic, $branch, $request->validated('transaction_no'), $transaction);

        return back();
    }

    public function post(StockTransactionRequest $request, Clinic $clinic, ClinicBranch $branch, int $transaction): RedirectResponse
    {
        $this->transactions->post($request->user(), $clinic, $branch, $transaction);

        return back();
    }

    public function reverse(StockTransactionRequest $request, Clinic $clinic, ClinicBranch $branch, int $transaction): RedirectResponse
    {
        $this->transactions->reverse($request->user(), $clinic, $branch, $transaction, is_string($request->input('reason')) ? $request->input('reason') : '');

        return back();
    }
}
