<?php

namespace App\Http\Controllers\Platform\Users;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveUserAccountRequest;
use App\Http\Requests\UserAccountStatusRequest;
use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\PlatformAccess;
use App\Services\Users\PlatformAccounts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    public function show(Request $request, User $account): Response
    {
        abort_unless($request->user()->can(Permission::MANAGE_USERS), 403);
        abort_unless($account->scope === 'platform', 404);

        $platform = app(PlatformAccess::class);
        $platformRoles = $account->roles()->orderBy('code')->get(['roles.id', 'roles.code', 'roles.name']);
        $audit = DB::table('audit_logs')
            ->where('entity_type', 'user')
            ->where('entity_id', (string) $account->id)
            ->orderByDesc('occurred_at')->limit(50)
            ->get(['action', 'entity_type', 'entity_id', 'occurred_at', 'actor_id', 'result', 'scope', 'source']);
        $roleHistory = DB::table('user_role_events')
            ->join('roles', 'roles.id', '=', 'user_role_events.role_id')
            ->leftJoin('users as actors', 'actors.id', '=', 'user_role_events.actor_id')
            ->where('user_role_events.user_id', $account->id)
            ->orderByDesc('user_role_events.occurred_at')
            ->get(['roles.code as role_code', 'user_role_events.action', 'user_role_events.occurred_at', 'actors.name as actor_name']);

        return Inertia::render('platform/security/users/show', [
            'account' => $account->only([
                'id', 'username', 'name', 'email', 'scope', 'is_active',
                'locale_code', 'last_login_at', 'email_verified_at', 'created_at', 'updated_at',
            ]),
            'roles' => $platformRoles,
            'effectivePermissions' => $platform->permissionCodes($account),
            'auditHistory' => $audit,
            'roleAssignmentHistory' => $roleHistory,
        ]);
    }

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', Rule::in(['all', 'active', 'inactive'])],
            'role' => ['nullable', 'string', 'max:64', Rule::exists('roles', 'code')->where('scope', 'platform')->whereNull('clinic_id')],
            'sort' => ['nullable', 'string', 'max:32'],
            'direction' => ['nullable', 'string', 'max:8'],
        ], [
            '*.exists' => __('Select an available filter option.'),
            '*.in' => __('Select an available filter option.'),
        ]) + [
            'q' => null,
            'status' => null,
            'role' => null,
            'sort' => 'name',
            'direction' => 'asc',
        ];
        $search = is_string($filters['q']) ? mb_substr(trim($filters['q']), 0, 120) : '';
        $sort = match ($filters['sort']) {
            'email' => 'email',
            'is_active' => 'is_active',
            'last_login_at' => 'last_login_at',
            'username' => 'username',
            default => 'name',
        };
        $status = $filters['status'] ?? 'all';
        $direction = $filters['direction'] === 'desc' ? 'desc' : 'asc';
        $query = User::query()->where('scope', 'platform')
            ->select(['id', 'username', 'name', 'email', 'scope', 'locale_code', 'is_active', 'last_login_at', 'email_verified_at', 'created_at'])
            ->selectSub(DB::table('user_roles')
                ->join('roles', 'roles.id', '=', 'user_roles.role_id')
                ->whereColumn('user_roles.user_id', 'users.id')
                ->where('roles.scope', 'platform')->whereNull('roles.clinic_id')
                ->select(DB::raw("group_concat(roles.code, ',')"))->limit(1), 'assigned_roles');
        if ($search !== '') {
            $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn (Builder $matches) => $matches
                ->whereRaw("LOWER(username) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(name) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(email) LIKE LOWER(?) ESCAPE '!'", [$pattern]));
        }
        if ($status !== 'all') {
            $query->where('is_active', $status === 'active');
        }
        if (filled($filters['role'])) {
            $query->whereExists(fn ($role) => $role
                ->select(DB::raw('1'))
                ->from('user_roles')
                ->join('roles', 'roles.id', '=', 'user_roles.role_id')
                ->whereColumn('user_roles.user_id', 'users.id')
                ->where('roles.scope', 'platform')->whereNull('roles.clinic_id')
                ->where('roles.code', $filters['role']));
        }
        if ($sort === 'last_login_at') {
            $query->orderByRaw('CASE WHEN last_login_at IS NULL THEN 1 ELSE 0 END');
        }

        $filters = ['q' => $search, 'sort' => $sort, 'status' => $status, 'role' => $filters['role'], 'direction' => $direction];
        $accounts = $query->orderBy($sort, $direction)->orderBy('id')->paginate(25, [
            'id', 'username', 'name', 'email', 'scope', 'locale_code', 'is_active', 'last_login_at',
            'email_verified_at', 'created_at',
        ])->appends($filters);
        $locked = PlatformAccounts::emailLockedIds($this->actor($request), $accounts->getCollection()->modelKeys());
        $accounts->getCollection()->each(fn (User $user) => $user->setAttribute('email_locked', in_array($user->id, $locked, true)));

        return Inertia::render('platform/security/users/index', [
            'accounts' => $accounts,
            'filters' => $filters,
            'roleOptions' => DB::table('roles')->where('scope', 'platform')->whereNull('clinic_id')->orderBy('code')->get(['code', 'name']),
            // Not named "locales": that shared prop feeds the interface language switcher.
            'languageOptions' => Locale::query()->where('is_active', true)->orderBy('code')->get(['code', 'native_name', 'english_name']),
        ]);
    }

    public function store(SaveUserAccountRequest $request, PlatformAccounts $accounts): RedirectResponse
    {
        $accounts->save($this->actor($request), new User, $request->all());

        return $this->done(__('User created.'));
    }

    public function update(SaveUserAccountRequest $request, User $account, PlatformAccounts $accounts): RedirectResponse
    {
        $accounts->save($this->actor($request), $account, $request->all());

        return $this->done(__('User updated.'));
    }

    public function status(UserAccountStatusRequest $request, User $account, PlatformAccounts $accounts): RedirectResponse
    {
        $data = $request->validated();
        $accounts->setActive($this->actor($request), $account, (bool) $data['is_active']);

        return $this->done(__('User status updated.'));
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
