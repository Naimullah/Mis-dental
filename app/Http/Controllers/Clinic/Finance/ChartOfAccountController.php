<?php

namespace App\Http\Controllers\Clinic\Finance;

use App\Http\Requests\Finance\ChartOfAccountRequest;
use App\Models\Clinics\Clinic;
use App\Models\Finance\ChartOfAccount;
use App\Models\Permissions\Permission;
use App\Services\Finance\ChartOfAccounts;
use Illuminate\Http\Request;
use Inertia\Inertia;

final class ChartOfAccountController
{
    public function index(Request $request, Clinic $clinic, ChartOfAccounts $accounts)
    {
        abort_unless($request->user()->can(Permission::VIEW_CHART_OF_ACCOUNTS), 403);
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'archived' => ['sometimes', 'boolean']]);

        return Inertia::render('clinic/chart-of-accounts/index', ['accounts' => $accounts->listing($request->user(), $clinic, $filters['q'] ?? '', (bool) ($filters['archived'] ?? false)),
            'parents' => ChartOfAccount::query()->where('clinic_id', $clinic->id)->orderBy('code')->get(['id', 'code', 'name']), 'filters' => $filters, 'clinic' => $clinic->only(['id', 'name']),
            'url' => route('clinic.chart-of-accounts.index', $clinic, false), 'canCreate' => $request->user()->can(Permission::CREATE_CHART_OF_ACCOUNTS), 'canUpdate' => $request->user()->can(Permission::UPDATE_CHART_OF_ACCOUNTS)]);
    }

    public function store(ChartOfAccountRequest $request, Clinic $clinic, ChartOfAccounts $accounts)
    {
        $accounts->save($request->user(), $clinic, null, $request->validated());

        return back();
    }

    public function update(ChartOfAccountRequest $request, Clinic $clinic, int $account, ChartOfAccounts $accounts)
    {
        $accounts->save($request->user(), $clinic, $account, $request->validated());

        return back();
    }

    public function archive(Request $request, Clinic $clinic, int $account, ChartOfAccounts $accounts)
    {
        $accounts->archive($request->user(), $clinic, $account);

        return back();
    }

    public function restore(Request $request, Clinic $clinic, int $account, ChartOfAccounts $accounts)
    {
        $accounts->restore($request->user(), $clinic, $account);

        return back();
    }
}
