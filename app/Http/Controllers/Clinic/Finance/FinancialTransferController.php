<?php

namespace App\Http\Controllers\Clinic\Finance;

use App\Enums\FinancialTransferStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\FinancialTransferRequest;
use App\Models\Clinics\Clinic;
use App\Models\Finance\FinancialTransfer;
use App\Policies\FinancialTransferPolicy;
use App\Services\Finance\FinancialTransfers;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class FinancialTransferController extends Controller
{
    public function __construct(private readonly FinancialTransfers $transfers, private readonly FinancialTransferPolicy $policy) {}

    public function index(Request $request, Clinic $clinic): Response
    {
        $actor = $request->user();
        $can = [];
        foreach (['view', 'create', 'update', 'post', 'reverse'] as $action) {
            $can[$action] = $this->policy->scope($actor, $clinic, $action);
        }
        abort_unless($can['view']['whole'] || $can['view']['branches'] !== [], 403);

        $q = $request->query('q');
        $status = $request->query('status');
        $account = $request->query('account');
        $date = function (string $key) use ($request): string {
            $value = $request->query($key);

            return is_string($value) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) ? $value : '';
        };
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'status' => is_string($status) && FinancialTransferStatus::tryFrom($status) ? $status : 'all',
            'account' => is_string($account) && ctype_digit($account) ? (int) $account : 0,
            'from' => $date('from'), 'to' => $date('to'),
            'sort' => in_array($request->query('sort'), ['transfer_no', 'from_amount'], true) ? $request->query('sort') : 'transferred_at',
            'dir' => $request->query('dir') === 'asc' ? 'asc' : 'desc',
        ];

        // A row is shown only when the actor may view both of its accounts.
        $visible = fn (string $alias): \Closure => function ($query) use ($can, $alias): void {
            $query->whereIn($alias.'.branch_id', $can['view']['branches']);
            if ($can['view']['whole']) {
                $query->orWhereNull($alias.'.branch_id');
            }
        };
        $query = FinancialTransfer::query()->where('financial_transfers.clinic_id', $clinic->id)
            ->join('financial_accounts as f', fn ($join) => $join->on('f.clinic_id', '=', 'financial_transfers.clinic_id')->on('f.id', '=', 'financial_transfers.from_account_id'))
            ->join('financial_accounts as t', fn ($join) => $join->on('t.clinic_id', '=', 'financial_transfers.clinic_id')->on('t.id', '=', 'financial_transfers.to_account_id'))
            ->where($visible('f'))->where($visible('t'))
            ->select(['financial_transfers.*', 'f.account_name as from_name', 'f.branch_id as from_branch', 't.account_name as to_name', 't.branch_id as to_branch']);
        if ($filters['status'] !== 'all') {
            $query->where('financial_transfers.status', $filters['status']);
        }
        if ($filters['account'] !== 0) {
            $query->where(fn ($where) => $where->where('from_account_id', $filters['account'])->orWhere('to_account_id', $filters['account']));
        }
        if ($filters['from'] !== '') {
            $query->whereDate('transferred_at', '>=', $filters['from']);
        }
        if ($filters['to'] !== '') {
            $query->whereDate('transferred_at', '<=', $filters['to']);
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("lower(transfer_no) LIKE ? ESCAPE '!'", [$term]);
        }

        $rows = $query->orderBy('financial_transfers.'.$filters['sort'], $filters['dir'])->orderByDesc('financial_transfers.id')
            ->paginate(20)->withQueryString()
            ->through(function (FinancialTransfer $transfer) use ($can): array {
                $branches = array_map(fn (mixed $branch): ?int => $branch === null ? null : (int) $branch,
                    [$transfer->getAttribute('from_branch'), $transfer->getAttribute('to_branch')]);

                return [
                    ...$transfer->only(['id', 'transfer_no', 'from_account_id', 'to_account_id', 'from_amount', 'from_currency_code', 'to_amount', 'to_currency_code', 'exchange_rate_snapshot']),
                    'from_name' => $transfer->getAttribute('from_name'), 'to_name' => $transfer->getAttribute('to_name'),
                    'status' => $transfer->status->value, 'transferred_on' => substr($transfer->transferred_at, 0, 10),
                    'can_update' => $this->policy->covers($can['update'], ...$branches),
                    'can_post' => $this->policy->covers($can['post'], ...$branches),
                    'can_reverse' => $this->policy->covers($can['reverse'], ...$branches),
                ];
            });

        $accounts = fn (array $scope): Builder => DB::table('financial_accounts')->where('clinic_id', $clinic->id)
            ->where(function ($query) use ($scope): void {
                $query->whereIn('branch_id', $scope['branches']);
                if ($scope['whole']) {
                    $query->orWhereNull('branch_id');
                }
            })->orderBy('account_name')->orderBy('id');
        $usable = fn (array $scope): array => $accounts($scope)->where('is_active', true)->whereNull('deleted_at')
            ->select(['id', 'account_name', 'legal_entity_id', 'currency_code',
                'minor_units' => DB::table('currencies')->select('minor_units')->whereColumn('code', 'financial_accounts.currency_code'),
            ])->get()->all();

        return Inertia::render('clinic/financial-transfers/index', [
            'clinic' => $clinic->only(['id', 'name']), 'filters' => $filters, 'transfers' => $rows,
            'accounts' => $accounts($can['view'])->get(['id', 'account_name']),
            'createAccounts' => $usable($can['create']),
            'updateAccounts' => $usable($can['update']),
        ]);
    }

    public function store(FinancialTransferRequest $request, Clinic $clinic): RedirectResponse
    {
        $this->transfers->create($request->user(), $clinic, $request->validated());

        return back();
    }

    public function update(FinancialTransferRequest $request, Clinic $clinic, int $transfer): RedirectResponse
    {
        $this->transfers->update($request->user(), $clinic, $transfer, $request->validated());

        return back();
    }

    public function cancel(FinancialTransferRequest $request, Clinic $clinic, int $transfer): RedirectResponse
    {
        $this->transfers->cancel($request->user(), $clinic, $transfer, $request->validated('reason'));

        return back();
    }

    public function post(FinancialTransferRequest $request, Clinic $clinic, int $transfer): RedirectResponse
    {
        $this->transfers->post($request->user(), $clinic, $transfer);

        return back();
    }

    public function reverse(FinancialTransferRequest $request, Clinic $clinic, int $transfer): RedirectResponse
    {
        $this->transfers->reverse($request->user(), $clinic, $transfer, $request->validated('reason'));

        return back();
    }
}
