<?php

namespace App\Http\Controllers\Platform\Roles;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreRoleRequest;
use App\Http\Requests\UpdateRoleRequest;
use App\Models\Clinics\Clinic;
use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Models\Roles\Role;
use App\Models\Roles\RoleTranslation;
use App\Models\Users\User;
use App\Services\RolePermissions\RolePermissionEditor;
use App\Services\Roles\RoleQuery;
use App\Services\Roles\RoleService;
use App\Services\Roles\RoleTranslations;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** P03.04 roles (platform administration). */
class RoleController extends Controller
{
    public function __construct(
        private readonly RoleService $roles,
        private readonly RoleQuery $query,
    ) {}

    public function index(Request $request, RoleTranslations $translations): Response
    {
        $filters = $this->query->filters($request);
        $languages = Locale::query()->orderBy('code')->get(['code', 'english_name', 'native_name', 'text_direction', 'is_active']);
        $activeCodes = array_values($languages->where('is_active', true)->map(fn (Locale $language): string => $language->code)->all());
        $requested = $request->query('locale');
        $locale = is_string($requested) && in_array($requested, $activeCodes, true) ? $requested : '';
        $roles = $this->query->build($filters, $locale, $activeCodes)
            ->with(['translations' => fn (HasMany $rows) => $rows->orderBy('locale_code')])
            ->paginate($filters['per_page'])->withQueryString();
        $roleTranslations = [];
        foreach ($roles->items() as $role) {
            $preferred = $translations->preferred($role, $locale === '' ? app()->getLocale() : $locale, $activeCodes);
            $roleTranslations[$role->id] = [
                'display_name' => $preferred->display_name ?? $role->name,
                'description' => $preferred?->description,
                'translations' => $role->translations->map(fn (RoleTranslation $row) => $row->only(['locale_code', 'display_name', 'description'])),
            ];
        }

        $clinicNames = Clinic::query()->orderBy('name')->orderBy('id')->pluck('name', 'id');

        $actor = $this->actor($request);

        return Inertia::render('platform/security/roles/index', [
            'abilities' => [
                'create' => $actor->can('create', Role::class),
                'update' => $actor->can(Permission::UPDATE_ROLES),
                'translate' => $actor->can(Permission::MANAGE_ROLES),
            ],
            'clinicOptions' => Clinic::query()->where('status', '<>', 'closed')->orderBy('name')->orderBy('id')->get(['id', 'name']),
            'roleClinics' => (object) collect($roles->items())->whereNotNull('clinic_id')
                ->mapWithKeys(fn (Role $role) => [$role->id => $clinicNames[$role->clinic_id] ?? null])->all(),
            // Roles of a closed clinic can no longer be renamed, so no Edit is offered for them.
            'closedClinicRoles' => collect($roles->items())->whereNotNull('clinic_id')
                ->whereIn('clinic_id', Clinic::query()->where('status', 'closed')->pluck('id'))->pluck('id')->values(),
            'roles' => $roles->through(fn (Role $role): array => [
                'id' => $role->id,
                'code' => $role->code,
                'name' => $role->name,
                'scope' => $role->scope,
                'is_system' => $role->is_system,
                'permission_count' => (int) $role->getAttribute('permission_count'),
                'platform_user_count' => (int) $role->getAttribute('platform_user_count'),
                'branch_assignment_count' => (int) $role->getAttribute('branch_assignment_count'),
            ]),
            'filters' => $filters,
            'languageOptions' => $languages,
            'translationLocale' => $locale,
            'roleTranslations' => $roleTranslations,
        ]);
    }

    public function show(Request $request, Role $role, RolePermissionEditor $editor): Response
    {
        $actor = $this->actor($request);
        abort_unless($actor->can(Permission::VIEW_ROLES), 403);

        $permissions = $role->permissions()->orderBy('code')->get(['permissions.id', 'permissions.code', 'permissions.description', 'permissions.sensitivity']);
        $platformUsers = $role->scope === 'platform'
            ? $role->users()->orderBy('users.name')->get(['users.id', 'users.username', 'users.name', 'users.is_active'])
            : collect();
        $branchAssignments = $role->scope === 'clinic'
            ? DB::table('user_branch_roles')
                ->join('user_branch_memberships', 'user_branch_memberships.id', '=', 'user_branch_roles.membership_id')
                ->join('users', 'users.id', '=', 'user_branch_memberships.user_id')
                ->join('clinics', 'clinics.id', '=', 'user_branch_memberships.clinic_id')
                ->join('clinic_branches', 'clinic_branches.id', '=', 'user_branch_memberships.branch_id')
                ->where('user_branch_roles.role_id', $role->id)
                ->orderBy('clinics.code')->orderBy('clinic_branches.code')->orderBy('users.name')
                ->get(['users.id as user_id', 'users.username', 'users.name', 'users.is_active',
                    'clinics.id as clinic_id', 'clinics.code as clinic_code',
                    'clinic_branches.id as branch_id', 'clinic_branches.code as branch_code',
                    'user_branch_memberships.status as membership_status', 'user_branch_memberships.is_primary'])
            : collect();
        $audit = DB::table('audit_logs')
            ->where('entity_type', 'role')
            ->where('entity_id', (string) $role->id)
            ->orderByDesc('occurred_at')->limit(50)
            ->get(['action', 'occurred_at', 'actor_id', 'result', 'scope', 'source', 'clinic_id']);

        $blocker = $editor->blocker($role);
        $canEdit = $actor->can(Permission::UPDATE_ROLES) && $blocker === null;

        return Inertia::render('platform/security/roles/show', [
            'role' => $role->only(['id', 'code', 'name', 'scope', 'is_system', 'clinic_id']),
            'permissionEditor' => [
                'can_edit' => $canEdit,
                'blocked_reason' => $actor->can(Permission::UPDATE_ROLES) ? $blocker : null,
                'catalog' => $canEdit ? $editor->catalog($role)->map(fn (object $row): array => (array) $row)->values() : [],
            ],
            'permissions' => $permissions,
            'platformUsers' => $platformUsers,
            'branchAssignments' => $branchAssignments,
            'translations' => $role->translations()->orderBy('locale_code')->get(['locale_code', 'display_name', 'description']),
            'auditHistory' => $audit,
        ]);
    }

    public function updateTranslation(Request $request, Role $role, Locale $locale, RoleTranslations $translations): RedirectResponse
    {
        $translations->save($this->actor($request), $role, $locale, $request->only(['display_name', 'description']));

        return $this->done(__('Translations for :name saved.', ['name' => $role->code]));
    }

    public function destroyTranslation(Request $request, Role $role, Locale $locale, RoleTranslations $translations): RedirectResponse
    {
        $translations->remove($this->actor($request), $role, $locale);

        return $this->done(__('Translation removed.'));
    }

    public function store(StoreRoleRequest $request): RedirectResponse
    {
        $role = $this->roles->create($this->actor($request), $request->only(['code', 'name', 'scope', 'clinic_id', 'is_system']));

        return $this->done(__('Role :code created.', ['code' => $role->code]));
    }

    public function update(UpdateRoleRequest $request, Role $role): RedirectResponse
    {
        $this->roles->rename($this->actor($request), $role->id, $request->only(['code', 'name', 'scope', 'clinic_id', 'is_system']));

        return $this->done(__('Role :code updated.', ['code' => $role->code]));
    }

    public function updatePermissions(Request $request, Role $role, RolePermissionEditor $editor): RedirectResponse
    {
        $data = $request->validate([
            'permissions' => ['present', 'array', 'max:500'],
            'permissions.*' => ['string', 'max:100'],
        ]);

        $result = $editor->sync($this->actor($request), $role->id, $data['permissions']);

        return $this->done(__('Permissions of :code saved: :granted added, :revoked removed.', [
            'code' => $role->code, 'granted' => count($result['granted']), 'revoked' => count($result['revoked']),
        ]));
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
