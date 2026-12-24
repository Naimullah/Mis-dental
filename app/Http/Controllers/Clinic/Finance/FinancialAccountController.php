<?php

namespace App\Http\Controllers\Clinic\Finance;

use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\FinancialAccountRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Finance\FinancialAccount;
use App\Policies\FinancialAccountPolicy;
use App\Services\Finance\FinancialAccountService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class FinancialAccountController extends Controller
{
    /** Columns that may leave the server: never the identifier. */
    private const COLUMNS = ['id', 'branch_id', 'code', 'account_name', 'account_type', 'currency_code', 'is_default', 'allow_negative', 'is_active', 'deleted_at'];

    public function __construct(
        private readonly FinancialAccountService $accounts,
        private readonly FinancialAccountPolicy $policy,
    ) {}

    /** JSON for API calls; the Inertia page for the browser. Search covers code and name only. */
    public function index(Request $request, string $clinic, ClinicBranch $branch): JsonResponse|Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:180'],
            'status' => [Rule::in(['all', 'active', 'inactive', 'archived'])],
            'scope' => [Rule::in(['all', 'branch', 'entity'])],
            'account_type' => ['nullable', Rule::in(FinancialAccount::TYPES)],
            'currency_code' => ['nullable', 'string', 'regex:/\A[A-Z]{3}\z/'],
            'sort' => [Rule::in(['code', 'account_name', 'account_type', 'currency_code'])],
            'dir' => [Rule::in(['asc', 'desc'])],
            'per_page' => ['integer', Rule::in([10, 25, 50, 100])],
            'page' => ['integer', 'min:1'],
        ]);
        $query = $this->accounts->visible($request->user(), $branch);
        $this->filter($query, $filters);

        $page = $query->orderBy($filters['sort'] ?? 'code', $filters['dir'] ?? 'asc')->orderBy('id')
            ->paginate($filters['per_page'] ?? 25, self::COLUMNS)
            ->appends($filters);

        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($page)->header('Cache-Control', 'private, no-store');
        }

        $abilities = $this->policy->abilities($request->user(), $branch);

        return Inertia::render('clinic/financial-accounts/index', [
            'branch' => ['id' => $branch->getKey(), 'name' => $branch->name],
            'accounts' => $page,
            'filters' => $filters,
            'accountTypes' => FinancialAccount::TYPES,
            'currencies' => DB::table('currencies')->where('is_active', true)->orderBy('code')->pluck('code'),
            'canOpen' => $abilities['create'] && $this->accounts->openable($branch),
            'abilities' => $abilities,
            'base' => route('clinic.financial_accounts.index', [$branch->clinic_id, $branch->getKey()], false),
        ]);
    }

    public function store(FinancialAccountRequest $request, string $clinic, ClinicBranch $branch): RedirectResponse
    {
        $this->accounts->create($request->user(), $branch, $request->validated());

        return back(303);
    }

    public function update(FinancialAccountRequest $request, string $clinic, ClinicBranch $branch, int $account): RedirectResponse
    {
        $this->accounts->update($request->user(), $branch, $account, $request->validated());

        return back(303);
    }

    public function archive(FinancialAccountRequest $request, string $clinic, ClinicBranch $branch, int $account): RedirectResponse
    {
        $this->accounts->archive($request->user(), $branch, $account);

        return back(303);
    }

    public function restore(FinancialAccountRequest $request, string $clinic, ClinicBranch $branch, int $account): RedirectResponse
    {
        $this->accounts->restore($request->user(), $branch, $account);

        return back(303);
    }

    public function reveal(FinancialAccountRequest $request, string $clinic, ClinicBranch $branch, int $account): JsonResponse
    {
        return response()->json(['masked' => $this->accounts->reveal($request->user(), $branch, $account)])
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * @param  Builder<FinancialAccount>  $query
     * @param  array<string, mixed>  $filters
     */
    private function filter(Builder $query, array $filters): void
    {
        $status = $filters['status'] ?? 'all';
        if ($status === 'archived') {
            $query->onlyTrashed();
        } elseif ($status !== 'all') {
            $query->where('is_active', $status === 'active');
        }
        $scope = $filters['scope'] ?? 'all';
        if ($scope === 'branch') {
            $query->whereNotNull('branch_id');
        } elseif ($scope === 'entity') {
            $query->whereNull('branch_id');
        }
        foreach (['account_type', 'currency_code'] as $field) {
            if (($filters[$field] ?? null) !== null) {
                $query->where($field, $filters[$field]);
            }
        }
        $term = trim((string) ($filters['q'] ?? ''));
        if ($term !== '') {
            $like = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(code LIKE ? ESCAPE '!' OR account_name LIKE ? ESCAPE '!')", [$like, $like]);
        }
    }
}
