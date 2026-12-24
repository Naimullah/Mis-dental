<?php

namespace App\Services\RolePermissions;

use App\Models\Permissions\Permission;
use App\Models\Roles\Role;
use App\Models\Users\User;
use App\Models\Users\UserBranchMembership;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use SensitiveParameter;

final class AdministratorBaseline
{
    private const PREFIX = 'Local administrator baseline v2 ';

    private const LOCAL_PASSWORD_PREFIX = 'Local administrator baseline local password v1 ';

    private const CLINIC_MEMBERSHIPS = [
        ['membership_id' => 1, 'user_id' => 5, 'clinic_id' => 1, 'branch_id' => 1, 'clinic_code' => 'KBL', 'branch_code' => 'MAIN', 'role' => 'clinic_admin'],
        ['membership_id' => 2, 'user_id' => 6, 'clinic_id' => 1, 'branch_id' => 1, 'clinic_code' => 'KBL', 'branch_code' => 'MAIN', 'role' => 'clinic_sub_admin'],
    ];

    private const MATRIX = [
        'platform_admin' => [
            Permission::VIEW_CLINICS, Permission::CREATE_CLINICS, Permission::UPDATE_CLINICS, Permission::MANAGE_CLINICS,
            Permission::VIEW_CLINIC_LEGAL_ENTITIES, Permission::MANAGE_CLINIC_LEGAL_ENTITIES,
            Permission::MANAGE_USERS, Permission::VIEW_ROLES, Permission::VIEW_CATALOG, Permission::MANAGE_MASTER_DATA,
            Permission::VIEW_SUBSCRIPTION_PLANS, Permission::EDIT_SUBSCRIPTION_PLANS, Permission::CHANGE_SUBSCRIPTION_PLAN_STATUS,
            Permission::VIEW_SUBSCRIPTION_PLAN_PRICES, Permission::MANAGE_SUBSCRIPTION_PLAN_PRICES,
            Permission::VIEW_CLINIC_SUBSCRIPTIONS, Permission::MANAGE_CLINIC_SUBSCRIPTIONS,
            Permission::VIEW_SUBSCRIPTION_EVENTS, Permission::VIEW_AUDIT_LOGS,
            Permission::VIEW_CLINIC_USERS, Permission::MANAGE_CLINIC_USERS,
            Permission::VIEW_BRANCH_MEMBERSHIPS, Permission::MANAGE_BRANCH_MEMBERSHIPS,
            Permission::VIEW_BRANCH_ROLES, Permission::MANAGE_BRANCH_ROLES,
            Permission::MANAGE_USER_ROLES,
        ],
        'clinic_admin' => [
            Permission::VIEW_CLINIC_DASHBOARD,
            Permission::VIEW_CLINIC_BRANCH_DASHBOARD,
            Permission::VIEW_CLINIC_USERS_SCOPED,
            Permission::CREATE_CLINIC_USERS_SCOPED,
            Permission::UPDATE_CLINIC_USERS_SCOPED,
            Permission::UPDATE_CLINIC_USER_STATUS_SCOPED,
            Permission::VIEW_CLINIC_BRANCHES_SCOPED,
            Permission::VIEW_CLINIC_MEMBERSHIPS_SCOPED,
            Permission::MANAGE_CLINIC_MEMBERSHIPS_SCOPED,
            Permission::MANAGE_CLINIC_MEMBERSHIP_ROLES_SCOPED,
            Permission::VIEW_CLINIC_SETTINGS_SCOPED,
            Permission::UPDATE_CLINIC_SETTINGS_SCOPED,
            Permission::VIEW_BRANCH_GENDERS,
        ],
        'clinic_sub_admin' => [
            Permission::VIEW_CLINIC_BRANCH_DASHBOARD,
            Permission::VIEW_CLINIC_USERS_SCOPED,
            Permission::VIEW_CLINIC_MEMBERSHIPS_SCOPED,
            Permission::VIEW_BRANCH_GENDERS,
        ],
    ];

    public function __construct(
        private readonly RolePermissionOwnerAuthorizer $owner,
        private readonly RolePermissionWorkflow $workflow,
        private readonly AuditTrail $audit,
        private readonly TwoFactorAuthenticationProvider $mfa,
    ) {}

    public function localPasswordApprovalEnabled(): bool
    {
        if (! app()->environment(['local', 'testing'])) {
            return false;
        }
        if (config('auth.local_development.admin_baseline_auth_mode') !== 'password') {
            return false;
        }
        if (DB::connection()->getDriverName() !== 'sqlite') {
            return false;
        }
        $database = (string) DB::connection()->getDatabaseName();
        if (app()->environment('testing')) {
            return $database === ':memory:' || $database !== '';
        }
        $expected = realpath(base_path('database/database.sqlite'));
        $actual = realpath($database);

        return $expected !== false && $actual !== false && hash_equals($expected, $actual);
    }

    /** @return array<string, mixed> */
    public function preview(): array
    {
        $owner = $this->actor();

        return DB::transaction(function () use ($owner): array {
            $targets = $this->targets();
            $reason = $this->workflow->activeRequests()->where('requested_by', $owner->id)
                ->where(function ($query): void {
                    $query->where('reason', 'like', self::PREFIX.'%')
                        ->orWhere('reason', 'like', self::LOCAL_PASSWORD_PREFIX.'%');
                })->orderByDesc('id')->value('reason');
            $prefixLength = is_string($reason)
                ? (str_starts_with($reason, self::LOCAL_PASSWORD_PREFIX) ? strlen(self::LOCAL_PASSWORD_PREFIX) : strlen(self::PREFIX))
                : 0;
            $batch = is_string($reason) ? substr($reason, $prefixLength, 36) : null;

            return [
                'matrix' => $this->matrix(), 'current' => $this->current($targets), ...$this->impact($targets),
                'active_batch' => is_string($batch) && Str::isUuid($batch) ? $batch : null,
            ];
        });
    }

    public function request(): ?string
    {
        $actor = $this->actor();
        $minutes = config('role-permissions.approval_expiry_minutes');
        abort_unless(is_int($minutes) && $minutes >= 1 && $minutes <= 60, 500);

        return DB::transaction(function () use ($actor, $minutes): ?string {
            $owner = $this->workflow->lockOwner($actor);
            if (! $this->localPasswordApprovalEnabled()) {
                $this->requireConfirmedMfa($owner);
            }
            $targets = $this->targets();
            $current = $this->current($targets);
            if ($current === array_map(fn (array $codes): array => collect($codes)->sort()->values()->all(), $this->matrix())) {
                return null;
            }
            $snapshot = $this->reviewedSnapshot($targets);
            if ($this->workflow->activeRequests()->where('requested_by', $owner->id)
                ->where(function ($query): void {
                    $query->where('reason', 'like', self::PREFIX.'%')
                        ->orWhere('reason', 'like', self::LOCAL_PASSWORD_PREFIX.'%');
                })->exists()) {
                $this->reject('A baseline request is already active. Resume it or wait for it to expire.');
            }

            $batch = (string) Str::uuid();
            $reason = $this->reason($batch, $snapshot);
            $now = now();
            foreach ($targets as [$role, $permission]) {
                $id = $this->workflow->requests()->insertGetId([
                    'role_id' => $role->id, 'permission_id' => $permission->id,
                    'operation' => 'assign', 'requested_by' => $owner->id, 'status' => 'pending',
                    'reason' => $reason, 'request_hash' => hash('sha256', random_bytes(32)),
                    'expires_at' => $now->copy()->addMinutes($minutes), 'created_at' => $now, 'updated_at' => $now,
                ]);
                $row = $this->workflow->change($id, $owner, 'pending', 'assign');
                $this->save($id, ['request_hash' => $this->workflow->seal($row, $permission)]);
                $this->audit->record('permission.grant_requested', 'role_permission_request', $id, $owner);
            }
            $auditId = $this->audit->record('permission.baseline_requested', 'role_permission_baseline', $batch, $owner);
            $this->audit->recordChanges($auditId, ['impact_snapshot' => [null, $snapshot]]);

            return $batch;
        }, 3);
    }

    public function approve(string $batch, #[SensitiveParameter] string $password, #[SensitiveParameter] string $code): void
    {
        abort_unless(! $this->localPasswordApprovalEnabled(), 403);
        $this->actor();
        $actor = $this->owner->confirmPassword($password);
        $key = 'administrator-baseline-mfa:'.$actor->id;
        abort_if(RateLimiter::hit($key, 600) > 5, 429);

        DB::transaction(function () use ($actor, $batch, $code): void {
            $owner = $this->workflow->lockOwner($actor);
            $this->requireConfirmedMfa($owner);
            abort_unless(hash_equals($actor->password, $owner->password), 403);
            $targets = $this->targets();
            $rows = $this->rows($batch, $owner, 'pending', $targets, $this->reviewedSnapshot($targets));
            $secret = $owner->two_factor_secret;
            abort_unless(is_string($secret) && $this->mfa->verify(Fortify::currentEncrypter()->decrypt($secret), $code), 403);
            $now = now()->format('Y-m-d H:i:s');
            foreach ($rows as [$row, $permission]) {
                $approved = [
                    'status' => 'approved', 'approved_by' => $owner->id, 'approved_at' => $now,
                    'owner_password_verified_at' => $now, 'owner_mfa_verified_at' => $now, 'updated_at' => $now,
                ];
                $this->save((int) $row->id, $approved + [
                    'request_hash' => $this->workflow->seal((object) array_replace((array) $row, $approved), $permission),
                ]);
                $this->audit->record('permission.approved', 'role_permission_request', (int) $row->id, $owner);
            }
            $this->audit->record('permission.baseline_approved', 'role_permission_baseline', $batch, $owner);
        }, 3);
        RateLimiter::clear($key);
    }

    public function approveWithLocalPassword(string $batch, #[SensitiveParameter] string $password): void
    {
        abort_unless($this->localPasswordApprovalEnabled(), 403);
        $this->actor();
        $actor = $this->owner->confirmPassword($password);
        $key = 'administrator-baseline-mfa:'.$actor->id;
        abort_if(RateLimiter::hit($key, 600) > 5, 429);

        DB::transaction(function () use ($actor, $batch): void {
            $owner = $this->workflow->lockOwner($actor);
            abort_unless($owner->is_active && $owner->id === 1, 403);
            $targets = $this->targets();
            $rows = $this->rows($batch, $owner, 'pending', $targets, $this->reviewedSnapshot($targets));
            $now = now()->format('Y-m-d H:i:s');
            foreach ($rows as [$row, $permission]) {
                $approved = [
                    'status' => 'approved',
                    'approved_by' => $owner->id,
                    'approved_at' => $now,
                    'owner_password_verified_at' => $now,
                    'owner_mfa_verified_at' => null,
                    'updated_at' => $now,
                ];
                $this->save((int) $row->id, $approved + [
                    'request_hash' => $this->workflow->seal((object) array_replace((array) $row, $approved), $permission),
                ]);
                $this->audit->record('permission.approved', 'role_permission_request', (int) $row->id, $owner);
            }
            $auditId = $this->audit->record('permission.baseline_approved', 'role_permission_baseline', $batch, $owner);
            $this->audit->recordChanges($auditId, ['authentication_method' => [null, 'local_password_confirmation']]);
        }, 3);
        RateLimiter::clear($key);
    }

    public function execute(string $batch): void
    {
        $actor = $this->actor();
        DB::transaction(function () use ($actor, $batch): void {
            $owner = $this->workflow->lockOwner($actor);
            if (! $this->localPasswordApprovalEnabled()) {
                $this->requireConfirmedMfa($owner);
            } else {
                abort_unless($owner->is_active && $owner->id === 1, 403);
            }
            $targets = $this->targets();
            $rows = $this->rows($batch, $owner, 'approved', $targets, $this->reviewedSnapshot($targets));
            $now = now()->format('Y-m-d H:i:s');
            foreach ($rows as [$row]) {
                $passwordMode = $this->localPasswordApprovalEnabled()
                    && str_starts_with((string) $row->reason, self::LOCAL_PASSWORD_PREFIX);
                $validPasswordProof = $row->approved_at !== null
                    && $row->approved_at === $row->owner_password_verified_at
                    && $row->owner_mfa_verified_at === null
                    && $row->approved_at >= now()->subMinutes((int) config('auth.password_timeout', 10800) / 60)->format('Y-m-d H:i:s');
                $validMfaProof = $row->approved_at !== null
                    && $row->approved_at === $row->owner_password_verified_at
                    && $row->approved_at === $row->owner_mfa_verified_at;
                if ($this->localPasswordApprovalEnabled() && ! $passwordMode) {
                    $this->reject('A local password-confirmed approval is required.');
                }
                if ((int) $row->approved_by !== $owner->id
                    || ! ($passwordMode ? $validPasswordProof : $validMfaProof)
                    || $row->approved_at < $row->created_at || $row->approved_at > $now || $row->expires_at <= $now) {
                    $this->reject('Valid recent owner approval and MFA are required.');
                }
                $this->save((int) $row->id, ['status' => 'consumed', 'consumed_at' => $now, 'updated_at' => $now]);
                abort_unless($this->workflow->assignments((int) $row->role_id, (int) $row->permission_id)
                    ->insert(['role_id' => $row->role_id, 'permission_id' => $row->permission_id]), 500);
                abort_unless(DB::table('role_permission_change_audits')->insert([
                    'change_request_id' => $row->id, 'role_id' => $row->role_id, 'permission_id' => $row->permission_id,
                    'performed_by' => $owner->id, 'operation' => 'assign', 'was_assigned' => false,
                    'is_assigned' => true, 'created_at' => $now,
                ]), 500);
                $this->audit->record('permission.granted', 'role_permission', "$row->role_id:$row->permission_id", $owner);
            }
            $this->audit->record('permission.baseline_applied', 'role_permission_baseline', $batch, $owner);
        }, 3);
    }

    /** @return list<int> */
    private function fullAdminIds(): array
    {
        $ids = app()->environment(['local', 'testing'])
            ? config('role-permissions.local_full_platform_admin_ids', [])
            : [];
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    /** @return array<string, list<string>> */
    private function matrix(): array
    {
        if ($this->fullAdminIds() === []) {
            return self::MATRIX;
        }

        $codes = array_column(config('permissions.definitions'), 'code');

        return ['platform_admin' => array_values(array_filter($codes,
            static fn (string $code): bool => str_starts_with($code, 'platform.')
        ))];
    }

    private function actor(): User
    {
        abort_unless(app()->environment(['local', 'testing']), 404);
        $owner = $this->owner->authorize();
        abort_unless($owner->id === 1 && $owner->is_active, 403);
        if (! $this->localPasswordApprovalEnabled()) {
            abort_unless($owner->hasVerifiedEmail(), 403);
        }

        return $owner;
    }

    private function requireConfirmedMfa(User $owner): void
    {
        abort_unless($owner->hasVerifiedEmail() && filled($owner->two_factor_secret) && $owner->two_factor_confirmed_at !== null, 403);
    }

    /** @return array<string, array{Role, Permission}> */
    private function targets(): array
    {
        $targets = [];
        foreach ($this->matrix() as $roleCode => $codes) {
            $scope = $roleCode === 'platform_admin' ? 'platform' : 'clinic';
            $role = Role::query()->system()->whereNull('clinic_id')->where(['code' => $roleCode, 'scope' => $scope])->lockForUpdate()->sole();
            foreach ($codes as $code) {
                abort_unless(str_starts_with($code, $scope.'.'), 500);
                $permission = Permission::query()->where('code', $code)->lockForUpdate()->first();
                if (! $permission instanceof Permission) {
                    throw new \RuntimeException("Missing permission: {$code}");
                }
                $targets["$role->id:$permission->id"] = [$role, $permission];
            }
        }

        return $targets;
    }

    /** @param array<string, array{Role, Permission}> $targets
     * @return array<string, list<string>>
     */
    private function current(array $targets): array
    {
        $result = [];
        foreach ($targets as [$role]) {
            $result[$role->code] ??= array_values(DB::table('role_permissions')->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
                ->where('role_id', $role->id)->orderBy('permissions.code')->pluck('permissions.code')->map(fn ($code): string => (string) $code)->all());
        }

        return $result;
    }

    /** @param array<string, array{Role, Permission}> $targets
     * @return array{platform_users: list<int>, inactive_platform_users: list<int>, clinic_memberships: list<array{membership_id: int, user_id: int, clinic_id: int, branch_id: int, clinic_code: string, branch_code: string, role: string, eligible: bool, starts_at: string, ends_at: ?string}>}
     */
    private function impact(array $targets): array
    {
        $roles = collect($targets)->mapWithKeys(fn (array $pair): array => [$pair[0]->code => $pair[0]->id]);
        $platformUsers = DB::table('user_roles')->join('users', 'users.id', '=', 'user_roles.user_id')
            ->where('role_id', $roles['platform_admin'])->orderBy('user_id')->lockForUpdate();

        $memberships = DB::table('user_branch_roles as assignments')
            ->join('user_branch_memberships as memberships', 'memberships.id', '=', 'assignments.membership_id')
            ->join('roles', 'roles.id', '=', 'assignments.role_id')
            ->join('users', 'users.id', '=', 'memberships.user_id')
            ->join('clinics', 'clinics.id', '=', 'memberships.clinic_id')
            ->join('clinic_branches as branches', 'branches.id', '=', 'memberships.branch_id')
            ->whereIn('assignments.role_id', $roles->only(['clinic_admin', 'clinic_sub_admin'])->values()->all())
            ->orderBy('memberships.id')->orderBy('roles.code')->lockForUpdate()
            ->get(['memberships.id', 'memberships.user_id', 'memberships.clinic_id', 'memberships.branch_id',
                'memberships.status', 'memberships.is_primary', 'memberships.starts_at', 'memberships.ends_at',
                'roles.code', 'users.scope', 'users.is_active', 'clinics.status as clinic_status',
                'clinics.code as clinic_code', 'branches.code as branch_code', 'branches.status as branch_status',
                'branches.is_main_branch', 'branches.clinic_id as branch_clinic_id']);
        $at = UserBranchMembership::stamp(now());

        return [
            'platform_users' => array_values((clone $platformUsers)->where('users.scope', 'platform')->where('users.is_active', true)->pluck('user_id')->map(fn ($id): int => (int) $id)->all()),
            'inactive_platform_users' => array_values($platformUsers->where(fn ($query) => $query->where('users.is_active', false)
                ->orWhere('users.scope', '<>', 'platform'))->pluck('user_id')->map(fn ($id): int => (int) $id)->all()),
            'clinic_memberships' => array_values($memberships->map(fn ($row): array => [
                'membership_id' => (int) $row->id, 'user_id' => (int) $row->user_id,
                'clinic_id' => (int) $row->clinic_id, 'branch_id' => (int) $row->branch_id,
                'clinic_code' => (string) $row->clinic_code, 'branch_code' => (string) $row->branch_code,
                'role' => (string) $row->code,
                'eligible' => $row->status === 'active' && (bool) $row->is_primary
                    && $row->starts_at <= $at && $row->ends_at === null
                    && $row->scope === 'clinic' && (bool) $row->is_active
                    && $row->clinic_status === 'active' && $row->branch_status === 'active'
                    && (bool) $row->is_main_branch && (int) $row->branch_clinic_id === (int) $row->clinic_id,
                'starts_at' => (string) $row->starts_at, 'ends_at' => $row->ends_at === null ? null : (string) $row->ends_at,
            ])->all()),
        ];
    }

    /** @param array<string, array{Role, Permission}> $targets */
    private function reviewedSnapshot(array $targets): string
    {
        $impact = $this->impact($targets);
        $current = $this->current($targets);
        $adminIds = $this->fullAdminIds();
        $expected = $adminIds !== [] ? [] : array_map(fn (array $membership): array => $membership + ['eligible' => true], self::CLINIC_MEMBERSHIPS);
        $identities = array_map(fn (array $membership): array => array_diff_key($membership, ['starts_at' => true, 'ends_at' => true]), $impact['clinic_memberships']);
        if ($impact['platform_users'] !== ($adminIds ?: [2, 4]) || $impact['inactive_platform_users'] !== []
            || $identities !== $expected || array_filter($current) !== []) {
            $this->reject('Existing grants or affected accounts differ from the approved rollout.');
        }

        $proposed = array_values(array_map(fn (array $pair): array => [
            'role_id' => $pair[0]->id, 'role' => $pair[0]->code, 'scope' => $pair[0]->scope,
            'permission_id' => $pair[1]->id, 'permission' => $pair[1]->code,
            'sensitivity' => $pair[1]->sensitivity->value,
        ], $targets));

        return json_encode(['impact' => $impact, 'current' => $current, 'proposed' => $proposed], JSON_THROW_ON_ERROR);
    }

    private function reason(string $batch, string $snapshot): string
    {
        $prefix = $this->localPasswordApprovalEnabled() ? self::LOCAL_PASSWORD_PREFIX : self::PREFIX;

        return $prefix.$batch.' '.hash('sha256', $snapshot);
    }

    /** @param array<string, array{Role, Permission}> $targets
     * @return list<array{\stdClass, Permission}>
     */
    private function rows(string $batch, User $owner, string $status, array $targets, string $snapshot): array
    {
        abort_unless(Str::isUuid($batch), 404);
        $ids = $this->workflow->requests()->where('reason', $this->reason($batch, $snapshot))->orderBy('id')->pluck('id');
        $rows = [];
        foreach ($ids as $id) {
            $row = $this->workflow->change((int) $id, $owner, $status, 'assign');
            $key = "$row->role_id:$row->permission_id";
            if (! isset($targets[$key])) {
                $this->reject('The baseline contains an unexpected grant.');
            }
            [, $permission] = $targets[$key];
            $this->workflow->assertSealed($row, $permission);
            unset($targets[$key]);
            $rows[] = [$row, $permission];
        }
        if ($targets !== []) {
            $this->reject('The baseline is incomplete.');
        }

        return $rows;
    }

    /** @param array<string, mixed> $values */
    private function save(int $id, array $values): void
    {
        abort_unless($this->workflow->requests()->where('id', $id)->update($values) === 1, 500);
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['baseline' => $message]);
    }
}
