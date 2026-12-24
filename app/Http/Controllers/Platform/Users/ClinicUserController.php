<?php

namespace App\Http\Controllers\Platform\Users;

use App\Http\Controllers\Controller;
use App\Http\Requests\ResetClinicUserPasswordRequest;
use App\Http\Requests\SaveUserAccountRequest;
use App\Http\Requests\UserAccountStatusRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Users\ClinicAccounts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Clinic user accounts. Which clinic a user belongs to follows from their branch memberships. */
class ClinicUserController extends Controller
{
    public function show(Request $request, User $account): Response
    {
        abort_unless($request->user()->can(Permission::VIEW_CLINIC_USERS), 403);
        abort_unless($account->scope === 'clinic', 404);

        $membershipRows = $account->branchMemberships()
            ->with(['branch:id,clinic_id,code,name', 'branch.memberships'])
            ->orderBy('is_primary', 'desc')->orderBy('id')
            ->get(['id', 'user_id', 'clinic_id', 'branch_id', 'status', 'is_primary', 'starts_at', 'ends_at']);
        $access = app(BranchMembershipAccess::class);
        $permissionCodes = collect();
        foreach ($membershipRows as $membership) {
            $permissionCodes = $permissionCodes->merge($access->permissions($account, $membership->branch));
        }
        $audit = DB::table('audit_logs')
            ->where('entity_type', 'user')
            ->where('entity_id', (string) $account->id)
            ->orderByDesc('occurred_at')->limit(50)
            ->get(['action', 'occurred_at', 'actor_id', 'result', 'scope', 'source', 'clinic_id']);

        return Inertia::render('platform/tenants/clinic-users/show', [
            'account' => $account->only([
                'id', 'username', 'name', 'email', 'scope', 'is_active',
                'password_change_required', 'locale_code', 'last_login_at', 'email_verified_at', 'created_at', 'updated_at',
            ]),
            'memberships' => $membershipRows,
            'effectivePermissions' => $permissionCodes->unique()->sort()->values()->all(),
            'auditHistory' => $audit,
            'canManage' => $request->user()->can(Permission::MANAGE_CLINIC_USERS),
        ]);
    }

    public function clinicIndex(Request $request, Clinic $clinic): Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'string', Rule::in(['all', 'active', 'inactive'])],
            'role' => ['nullable', 'string', 'max:64', Rule::exists('roles', 'code')->where('scope', 'clinic')],
            'sort' => ['nullable', Rule::in(['name', 'username', 'email', 'is_active', 'last_login_at'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
        ]) + ['q' => null, 'status' => 'all', 'role' => null, 'sort' => 'name', 'direction' => 'asc'];

        $query = User::query()->where('scope', 'clinic')
            ->whereExists(fn ($membership) => $membership->select(DB::raw('1'))
                ->from('user_branch_memberships')
                ->whereColumn('user_branch_memberships.user_id', 'users.id')
                ->where('clinic_id', $clinic->id));
        if ($request->filled('branch_id')) {
            $query->whereExists(fn ($membership) => $membership->select(DB::raw('1'))
                ->from('user_branch_memberships')
                ->whereColumn('user_branch_memberships.user_id', 'users.id')
                ->where('clinic_id', $clinic->id)
                ->where('branch_id', (int) $request->input('branch_id')));
        }
        if (filled($filters['q'])) {
            $term = '%'.strtr((string) $filters['q'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match
                ->whereRaw("LOWER(name) LIKE LOWER(?) ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(username) LIKE LOWER(?) ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(email) LIKE LOWER(?) ESCAPE '!'", [$term]));
        }
        if (($filters['status'] ?? 'all') !== 'all') {
            $query->where('is_active', $filters['status'] === 'active');
        }
        if (filled($filters['role'])) {
            $query->whereExists(fn ($role) => $role->select(DB::raw('1'))
                ->from('user_branch_roles')
                ->join('user_branch_memberships', 'user_branch_memberships.id', '=', 'user_branch_roles.membership_id')
                ->join('roles', 'roles.id', '=', 'user_branch_roles.role_id')
                ->whereColumn('user_branch_memberships.user_id', 'users.id')
                ->where('user_branch_memberships.clinic_id', $clinic->id)
                ->where('roles.code', $filters['role']));
        }
        if ($filters['sort'] === 'last_login_at') {
            $query->orderByRaw('CASE WHEN last_login_at IS NULL THEN 1 ELSE 0 END');
        }

        $accounts = $query->orderBy($filters['sort'], $filters['direction'])->orderBy('id')->paginate(20)->withQueryString();
        $accountIds = $accounts->getCollection()->modelKeys();
        $branchId = $request->filled('branch_id') ? (int) $request->input('branch_id') : null;
        $membershipRows = DB::table('user_branch_memberships')
            ->leftJoin('clinics', 'clinics.id', '=', 'user_branch_memberships.clinic_id')
            ->leftJoin('clinic_branches', 'clinic_branches.id', '=', 'user_branch_memberships.branch_id')
            ->leftJoin('user_branch_roles', 'user_branch_roles.membership_id', '=', 'user_branch_memberships.id')
            ->leftJoin('roles', 'roles.id', '=', 'user_branch_roles.role_id')
            ->where('user_branch_memberships.clinic_id', $clinic->id)
            ->whereIn('user_branch_memberships.user_id', $accountIds)
            ->when($branchId !== null, fn ($memberships) => $memberships->where('user_branch_memberships.branch_id', $branchId))
            ->orderBy('user_branch_memberships.is_primary', 'desc')
            ->orderBy('user_branch_memberships.id')
            ->orderBy('roles.code')
            ->get([
                'user_branch_memberships.user_id', 'user_branch_memberships.id as membership_id',
                'user_branch_memberships.clinic_id', 'user_branch_memberships.branch_id',
                'user_branch_memberships.status as membership_status', 'user_branch_memberships.is_primary',
                'clinics.code as clinic_code', 'clinics.name as clinic_name',
                'clinic_branches.code as branch_code', 'roles.code as role',
            ])->groupBy('user_id');
        $branches = ClinicBranch::query()->where('clinic_id', $clinic->id)
            ->whereIn('id', $membershipRows->flatten(1)->pluck('branch_id')->unique())
            ->get()->keyBy('id');
        $branchAccess = app(BranchMembershipAccess::class);
        $accounts->getCollection()->each(function (User $account) use ($membershipRows, $branches, $branchAccess, $request, $clinic): void {
            $memberships = $membershipRows->get($account->id, collect())
                ->groupBy('membership_id')
                ->map(function ($rows) use ($branches, $branchAccess, $request, $clinic): array {
                    $membership = $rows->first();
                    $branch = $branches->get($membership->branch_id);
                    $canViewMemberships = $branch !== null
                        && in_array(Permission::VIEW_CLINIC_MEMBERSHIPS_SCOPED, $branchAccess->permissions($request->user(), $branch), true);
                    $context = [$clinic->id, $membership->branch_id];

                    return [
                        ...(array) $membership,
                        'roles' => $rows->pluck('role')->filter()->unique()->values()->all(),
                        'memberships_url' => $canViewMemberships
                            ? route('clinic.branches.memberships.index', $context, false)
                            : null,
                        'roles_url' => $canViewMemberships
                            ? route('clinic.branches.memberships.roles.index', [...$context, $membership->membership_id], false)
                            : null,
                    ];
                })->values()->all();
            $primary = collect($memberships)->first();

            $account->setAttribute('memberships', $memberships);
            $account->setAttribute('clinic_name', $primary['clinic_name'] ?? null);
            $account->setAttribute('branch_code', $primary['branch_code'] ?? null);
            $account->setAttribute('membership_status', $primary['membership_status'] ?? null);
            $account->setAttribute('system_role', $primary['role'] ?? null);
        });

        return Inertia::render('platform/tenants/clinic-users/index', [
            'filters' => $filters,
            'accounts' => $accounts,
            'clinicOptions' => collect([$clinic->only(['id', 'code', 'name'])])->map(fn ($row) => (object) $row),
            'branchOptions' => DB::table('clinic_branches')
                ->where('clinic_id', $clinic->id)
                ->orderBy('code')
                ->get(['id', 'code'])
                ->map(fn ($branch) => (object) ['id' => (int) $branch->id, 'code' => (string) $branch->code, 'clinic_name' => $clinic->name]),
            'roleOptions' => DB::table('roles')->where('scope', 'clinic')->orderBy('code')->get(['code', 'name']),
            'languageOptions' => Locale::query()->where('is_active', true)->orderBy('code')->get(['code', 'native_name', 'english_name']),
            'canManage' => $request->user()->can(Permission::UPDATE_CLINIC_USERS_SCOPED),
        ]);
    }

    public function branchIndex(Request $request, Clinic $clinic, ClinicBranch $branch): Response
    {
        $request->merge(['branch_id' => $branch->id]);

        return $this->clinicIndex($request, $clinic);
    }

    public function clinicShow(Request $request, Clinic $clinic, User $account): Response
    {
        abort_unless($account->scope === 'clinic', 404);
        abort_unless(DB::table('user_branch_memberships')->where(['user_id' => $account->id, 'clinic_id' => $clinic->id])->exists(), 404);

        return $this->renderScopedAccountShow($request, $account, $clinic);
    }

    public function branchShow(Request $request, Clinic $clinic, ClinicBranch $branch, User $account): Response
    {
        abort_unless($account->scope === 'clinic', 404);
        abort_unless(DB::table('user_branch_memberships')->where([
            'user_id' => $account->id, 'clinic_id' => $clinic->id, 'branch_id' => $branch->id,
        ])->exists(), 404);

        return $this->renderScopedAccountShow($request, $account, $clinic);
    }

    private function renderScopedAccountShow(Request $request, User $account, Clinic $clinic): Response
    {
        $membershipRows = $account->branchMemberships()
            ->where('clinic_id', $clinic->id)
            ->with(['branch:id,clinic_id,code,name'])
            ->orderBy('is_primary', 'desc')->orderBy('id')
            ->get(['id', 'user_id', 'clinic_id', 'branch_id', 'status', 'is_primary', 'starts_at', 'ends_at']);
        $access = app(BranchMembershipAccess::class);
        $permissionCodes = collect();
        foreach ($membershipRows as $membership) {
            if ($membership->branch !== null) {
                $permissionCodes = $permissionCodes->merge($access->permissions($account, $membership->branch));
            }
        }
        $audit = DB::table('audit_logs')
            ->where('entity_type', 'user')->where('entity_id', (string) $account->id)
            ->orderByDesc('occurred_at')->limit(50)
            ->get(['action', 'occurred_at', 'actor_id', 'result', 'scope', 'source', 'clinic_id']);

        return Inertia::render('platform/tenants/clinic-users/show', [
            'account' => $account->only([
                'id', 'username', 'name', 'email', 'scope', 'is_active',
                'password_change_required', 'locale_code', 'last_login_at', 'email_verified_at', 'created_at', 'updated_at',
            ]),
            'memberships' => $membershipRows,
            'effectivePermissions' => $permissionCodes->unique()->sort()->values()->all(),
            'auditHistory' => $audit,
            'canManage' => $request->user()->can(Permission::MANAGE_CLINIC_USERS),
        ]);
    }

    public function clinicStore(SaveUserAccountRequest $request, Clinic $clinic, ClinicAccounts $accounts): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->scope === 'clinic', 403);
        $accounts->saveScoped($actor, new User, [...$request->all(), 'scope' => 'clinic'], 'create');

        return back();
    }

    public function clinicUpdate(SaveUserAccountRequest $request, Clinic $clinic, User $account, ClinicAccounts $accounts): RedirectResponse
    {
        abort_unless(DB::table('user_branch_memberships')->where(['user_id' => $account->id, 'clinic_id' => $clinic->id])->exists(), 404);
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->scope === 'clinic', 403);
        $accounts->saveScoped($actor, $account, [...$request->all(), 'scope' => 'clinic'], 'update');

        return back();
    }

    public function clinicStatus(UserAccountStatusRequest $request, Clinic $clinic, User $account, ClinicAccounts $accounts): RedirectResponse
    {
        abort_unless(DB::table('user_branch_memberships')->where(['user_id' => $account->id, 'clinic_id' => $clinic->id])->exists(), 404);
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->scope === 'clinic', 403);
        $accounts->setActiveScoped($actor, $account, $request->boolean('is_active'));

        return back();
    }

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', Rule::in(['all', 'active', 'inactive'])],
            'clinic_id' => ['nullable', 'integer', 'min:1', Rule::exists('clinics', 'id')],
            'branch_id' => ['nullable', 'integer', 'min:1', Rule::exists('clinic_branches', 'id')],
            'role' => ['nullable', 'string', 'max:64', Rule::exists('roles', 'code')->where('scope', 'clinic')],
            'sort' => ['nullable', Rule::in(['name', 'username', 'email', 'is_active', 'last_login_at'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
        ], [
            '*.exists' => __('Select an available filter option.'),
            '*.in' => __('Select an available filter option.'),
        ]) + [
            'q' => null,
            'status' => null,
            'clinic_id' => null,
            'branch_id' => null,
            'role' => null,
            'sort' => 'name',
            'direction' => 'asc',
        ];

        $query = User::query()->where('scope', 'clinic')
            ->select(['id', 'username', 'name', 'email', 'locale_code', 'is_active', 'last_login_at']);
        if (filled($filters['q'])) {
            $term = '%'.strtr($filters['q'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match
                ->whereRaw("LOWER(name) LIKE LOWER(?) ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(username) LIKE LOWER(?) ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(email) LIKE LOWER(?) ESCAPE '!'", [$term]));
        }
        if (in_array($filters['status'], ['active', 'inactive'], true)) {
            $query->where('is_active', $filters['status'] === 'active');
        }
        if ($filters['clinic_id'] !== null || $filters['branch_id'] !== null || $filters['role'] !== null) {
            $query->whereExists(fn ($membership) => $membership
                ->selectRaw('1')
                ->from('user_branch_memberships as membership')
                ->whereColumn('membership.user_id', 'users.id')
                ->when($filters['clinic_id'] !== null, fn ($match) => $match->where('membership.clinic_id', $filters['clinic_id']))
                ->when($filters['branch_id'] !== null, fn ($match) => $match->where('membership.branch_id', $filters['branch_id']))
                ->when($filters['role'] !== null, fn ($match) => $match->whereExists(fn ($role) => $role
                    ->selectRaw('1')
                    ->from('user_branch_roles')
                    ->join('roles', 'roles.id', '=', 'user_branch_roles.role_id')
                    ->whereColumn('user_branch_roles.membership_id', 'membership.id')
                    ->where('roles.scope', 'clinic')
                    ->where('roles.code', $filters['role']))));
        }

        $filters['sort'] ??= 'name';
        $filters['direction'] ??= 'asc';

        if ($filters['sort'] === 'last_login_at') {
            $query->orderByRaw('CASE WHEN last_login_at IS NULL THEN 1 ELSE 0 END');
        }

        $accounts = $query->orderBy($filters['sort'], $filters['direction'])->orderBy('id')->paginate(20)->withQueryString();
        $locked = ClinicAccounts::emailLockedIds($request->user(), $accounts->getCollection()->modelKeys());
        $membershipRows = DB::table('user_branch_memberships')
            ->leftJoin('clinics', 'clinics.id', '=', 'user_branch_memberships.clinic_id')
            ->leftJoin('clinic_branches', 'clinic_branches.id', '=', 'user_branch_memberships.branch_id')
            ->leftJoin('user_branch_roles', 'user_branch_roles.membership_id', '=', 'user_branch_memberships.id')
            ->leftJoin('roles', 'roles.id', '=', 'user_branch_roles.role_id')
            ->whereIn('user_branch_memberships.user_id', $accounts->getCollection()->modelKeys())
            ->orderBy('user_branch_memberships.is_primary', 'desc')
            ->orderBy('user_branch_memberships.id')
            ->orderBy('roles.code')
            ->get([
                'user_branch_memberships.user_id', 'user_branch_memberships.id as membership_id',
                'user_branch_memberships.clinic_id', 'user_branch_memberships.branch_id',
                'user_branch_memberships.status as membership_status', 'user_branch_memberships.is_primary',
                'clinics.code as clinic_code', 'clinics.name as clinic_name',
                'clinic_branches.code as branch_code', 'roles.code as role',
            ])->groupBy('user_id');
        $canViewMemberships = $request->user()->can(Permission::VIEW_BRANCH_MEMBERSHIPS);
        $canViewRoles = $request->user()->can(Permission::VIEW_BRANCH_ROLES);
        $accounts->getCollection()->each(function (User $user) use ($locked, $membershipRows, $canViewMemberships, $canViewRoles): void {
            $user->setAttribute('email_locked', in_array($user->id, $locked, true));
            $memberships = $membershipRows->get($user->id, collect());
            $primary = $memberships->first();
            $user->setAttribute('clinic_name', $primary?->clinic_name);
            $user->setAttribute('branch_code', $primary?->branch_code);
            $user->setAttribute('membership_status', $primary?->membership_status);
            $user->setAttribute('system_role', $primary?->role);
            $user->setAttribute('memberships', $memberships->groupBy('membership_id')->map(function ($rows) use ($canViewMemberships, $canViewRoles): array {
                $membership = $rows->first();
                $context = [$membership->clinic_id, $membership->branch_id];

                return [
                    ...(array) $membership,
                    'roles' => $rows->pluck('role')->filter()->unique()->values()->all(),
                    'memberships_url' => $canViewMemberships
                        ? route('platform.tenants.clinics.branches.memberships.index', $context, false)
                        : null,
                    'roles_url' => $canViewMemberships && $canViewRoles
                        ? route('platform.tenants.clinics.branches.memberships.roles.index', [...$context, $membership->membership_id], false)
                        : null,
                ];
            })->values()->all());
        });

        return Inertia::render('platform/tenants/clinic-users/index', [
            'filters' => $filters,
            'accounts' => $accounts,
            'clinicOptions' => DB::table('clinics')->orderBy('name')->get(['id', 'code', 'name']),
            'branchOptions' => DB::table('clinic_branches')->join('clinics', 'clinics.id', '=', 'clinic_branches.clinic_id')
                ->orderBy('clinics.name')->orderBy('clinic_branches.code')
                ->get(['clinic_branches.id', 'clinic_branches.clinic_id', 'clinic_branches.code', 'clinics.name as clinic_name']),
            'roleOptions' => DB::table('roles')->where('scope', 'clinic')->orderBy('code')->get(['code', 'name']),
            'languageOptions' => Locale::query()->where('is_active', true)->orderBy('code')->get(['code', 'native_name', 'english_name']),
            'canManage' => $request->user()->can(Permission::MANAGE_CLINIC_USERS),
        ]);
    }

    public function store(SaveUserAccountRequest $request, ClinicAccounts $accounts): RedirectResponse
    {
        $accounts->save($request->user(), new User, [...$request->all(), 'scope' => $request->input('scope', 'clinic')]);

        return back();
    }

    public function update(SaveUserAccountRequest $request, User $account, ClinicAccounts $accounts): RedirectResponse
    {
        $accounts->save($request->user(), $account, [...$request->all(), 'scope' => $request->input('scope', 'clinic')]);

        return back();
    }

    public function status(UserAccountStatusRequest $request, User $account, ClinicAccounts $accounts): RedirectResponse
    {
        $accounts->setActive($request->user(), $account, $request->boolean('is_active'));

        return back();
    }

    public function temporaryPassword(
        ResetClinicUserPasswordRequest $request,
        User $account,
        ClinicAccounts $accounts,
    ): RedirectResponse {
        $accounts->setTemporaryPassword($request->user(), $account, $request->string('password')->toString());
        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Temporary password set. The user must change it at their next sign-in.'),
        ]);

        return back();
    }
}
