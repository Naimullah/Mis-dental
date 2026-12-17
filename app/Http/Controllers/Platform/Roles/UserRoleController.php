<?php

namespace App\Http\Controllers\Platform\Roles;

use App\Http\Controllers\Controller;
use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Models\Roles\Role;
use App\Models\Users\User;
use App\Services\Access\PlatformAccess;
use App\Services\Roles\RoleTranslations;
use App\Services\UserRoles\UserRoleAssignments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use stdClass;

class UserRoleController extends Controller
{
    public function index(Request $request, RoleTranslations $translations): Response
    {
        $data = $request->validate([
            'role_id' => ['nullable', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', Rule::in(['assigned_at', 'user', 'role'])],
            'dir' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', Rule::in([10, 25, 50, 100])],
        ]);
        $sort = $data['sort'] ?? 'assigned_at';
        $filters = [
            'role_id' => (string) ($data['role_id'] ?? ''),
            'q' => trim((string) ($data['q'] ?? '')),
            'sort' => $sort,
            // Newest assignments first by default; names A→Z.
            'dir' => $data['dir'] ?? ($sort === 'assigned_at' ? 'desc' : 'asc'),
            'per_page' => (int) ($data['per_page'] ?? 25),
        ];
        $sortColumn = ['assigned_at' => 'user_roles.assigned_at', 'user' => 'users.name', 'role' => 'roles.name'][$sort];
        $activeCodes = array_values(Locale::query()->where('is_active', true)->get(['code'])
            ->map(fn (Locale $language): string => $language->code)->all());
        $roleOptions = Role::query()->where('scope', 'platform')->whereNull('clinic_id')
            ->with('translations')->orderBy('name')->orderBy('id')->get(['id', 'name', 'code'])
            ->mapWithKeys(fn (Role $role): array => [$role->id => [
                'id' => $role->id,
                'name' => $translations->preferred($role, app()->getLocale(), $activeCodes)->display_name ?? $role->name,
                'code' => $role->code,
            ]]);
        $protectedIds = array_filter([$this->actor($request)->id, config('role-permissions.owner_user_id')]);
        $users = User::query()->where('scope', 'platform');

        $assignments = DB::table('user_roles')
            ->join('users', 'users.id', '=', 'user_roles.user_id')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->leftJoin('users as assigners', 'assigners.id', '=', 'user_roles.assigned_by')
            ->where('users.scope', 'platform')
            ->where('roles.scope', 'platform')
            ->whereNull('roles.clinic_id')
            ->when($filters['role_id'] !== '', fn ($query) => $query->where('user_roles.role_id', (int) $filters['role_id']))
            ->when($filters['q'] !== '', function ($query) use ($filters) {
                $term = '%'.addcslashes(mb_strtolower($filters['q']), '\\%_').'%';
                $query->where(fn ($where) => $where
                    ->whereRaw("LOWER(users.username) LIKE ? ESCAPE '\\'", [$term])
                    ->orWhereRaw("LOWER(users.name) LIKE ? ESCAPE '\\'", [$term])
                    ->orWhereRaw("LOWER(roles.name) LIKE ? ESCAPE '\\'", [$term])
                    ->orWhereRaw("LOWER(roles.code) LIKE ? ESCAPE '\\'", [$term]));
            })
            ->orderBy($sortColumn, $filters['dir'])
            ->orderBy('user_roles.user_id')
            ->orderBy('user_roles.role_id')
            ->paginate($filters['per_page'], [
                'user_roles.user_id', 'user_roles.role_id', 'user_roles.assigned_at',
                'users.username', 'users.name as user_name', 'roles.name as role_name',
                'roles.scope', 'assigners.name as assigned_by_name',
            ])->appends($filters);

        $permissions = app(PlatformAccess::class)->permissionCodesForUsers(
            $assignments->getCollection()->pluck('user_id')->unique()->values()->all()
        );
        $assignments->through(function (stdClass $assignment) use ($roleOptions, $protectedIds, $permissions): stdClass {
            $assignment->can_revoke = ! in_array((int) $assignment->user_id, $protectedIds, true);
            $assignment->assigned_at = Date::parse($assignment->assigned_at)->toIso8601String();
            $assignment->role_name = $roleOptions->get($assignment->role_id)['name'] ?? $assignment->role_name;
            $assignment->effective_permissions = $permissions[$assignment->user_id] ?? [];

            return $assignment;
        });

        return Inertia::render('platform/security/user-roles/index', [
            'canViewBranchRoles' => $this->actor($request)->can([
                Permission::VIEW_CLINICS, Permission::VIEW_BRANCH_MEMBERSHIPS, Permission::VIEW_BRANCH_ROLES,
            ]),
            'assignments' => $assignments,
            'roleOptions' => $roleOptions->values(),
            'userOptions' => $users->where('is_active', true)->whereKeyNot($protectedIds)
                ->orderBy('name')->orderBy('id')->get(['id', 'name', 'username']),
            'filters' => $filters,
        ]);
    }

    public function store(Request $request, UserRoleAssignments $assignments): RedirectResponse
    {
        $assignments->grant($this->actor($request), $request->all());
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Role assigned.')]);

        return back();
    }

    public function destroy(Request $request, UserRoleAssignments $assignments): RedirectResponse
    {
        $assignments->revoke($this->actor($request), $request->all());
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Role revoked.')]);

        return back(status: 303);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
