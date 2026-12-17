<?php

namespace App\Services\Users;

use App\Concerns\AccountFieldMessages;
use App\Concerns\PasswordValidationRules;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\PlatformAccess;
use App\Services\Audit\AuditTrail;
use App\Support\SafeText;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

class PlatformAccounts
{
    use AccountFieldMessages;
    use PasswordValidationRules;

    /** The kind of account this service maintains, and the permission that allows it. */
    protected function scope(): string
    {
        return 'platform';
    }

    protected function permission(): string
    {
        return Permission::MANAGE_USERS;
    }

    /** @param array<string, mixed> $input */
    public function save(User $actor, User $account, array $input, bool $verifyNewEmail = true, ?string $permissionOverride = null): void
    {
        Gate::forUser($actor)->authorize($permissionOverride ?? $this->permission());
        abort_if($account->exists && $account->scope !== $this->scope(), 404);
        $this->protectOwner($actor, $account);
        foreach (['username', 'email', 'name'] as $field) {
            if (is_string($input[$field] ?? null)) {
                $value = SafeText::normalize($input[$field]);
                $input[$field] = $field === 'name' ? $value : Str::lower($value);
            }
        }

        $username = Rule::unique('users', 'username');
        $email = Rule::unique('users', 'email');
        if ($account->exists) {
            $username->ignore($account->id);
            $email->ignore($account->id);
        }

        // An unchanged language is not a new choice: it stays even if since disabled.
        if ($account->exists && array_key_exists('locale_code', $input) && $input['locale_code'] === $account->locale_code) {
            unset($input['locale_code']);
        }

        $attributes = Validator::make($input, [
            'username' => ['bail', 'required', 'string', 'max:64', 'regex:/\A[a-z0-9][a-z0-9._-]*\z/', $username],
            'email' => ['bail', 'required', 'string', 'email', 'max:255', $email],
            'name' => ['bail', 'required', 'string', 'max:255', SafeText::rule()],
            'scope' => ['required', Rule::in([$this->scope()])],
            'locale_code' => ['nullable', 'string', 'max:20', Rule::exists('locales', 'code')
                ->where(fn (Builder $query) => $query->where('is_active', true))],
            'password' => $account->exists
                ? ['sometimes', 'nullable', 'string', PasswordRule::default(), $this->hashableLength(), 'confirmed']
                : $this->passwordRules(),
        ], $this->accountMessages() + array_fill_keys(
            ['locale_code.string', 'locale_code.max', 'locale_code.exists'],
            __('Choose an enabled language.'),
        ), $this->accountAttributes())->validate();
        unset($attributes['scope']);
        if ($account->exists) {
            unset($attributes['password_confirmation']);
            if (($attributes['password'] ?? null) === null || $attributes['password'] === '') {
                unset($attributes['password']);
            }
        } else {
            $attributes['scope'] = $this->scope();
        }
        $passwordChanging = $account->exists && array_key_exists('password', $attributes);

        $created = ! $account->exists;
        try {
            $saved = DB::transaction(function () use ($account, $attributes, $actor, $created, $passwordChanging, $verifyNewEmail, $permissionOverride): bool {
                $actor = $this->lockMaintainer($actor, $account, $permissionOverride);
                $record = $created ? $account : $this->locked($account);
                $before = UserChangeAudit::snapshot($record);
                if (! $created && Str::lower($record->email) === $attributes['email']) {
                    unset($attributes['email']);
                } elseif (! $created && self::emailLockedIds($actor, [$record->id]) !== []) {
                    return false;
                }
                $record->forceFill($attributes);
                if ($passwordChanging) {
                    $record->password_change_required = false;
                }
                if ($created) {
                    // An address entered by a platform maintainer counts as verified (P03.03).
                    $record->email_verified_at = $verifyNewEmail ? now() : null;
                } elseif ($record->isDirty('email')) {
                    // A changed address must be verified again.
                    $record->email_verified_at = null;
                }
                $record->saveOrFail();
                UserChangeAudit::record($this->audit($actor, $record, $created ? 'created' : 'updated'), $before, $record);
                if ($passwordChanging) {
                    $record->forceFill(['remember_token' => Str::random(60)])->saveOrFail();
                    app(SessionRevocation::class)->purge($record);
                    app(AuditTrail::class)->record('user.password_changed', 'user', $record->id, $actor);
                }

                return true;
            });
        } catch (UniqueConstraintViolationException $exception) {
            $field = str_contains($exception->getPrevious()?->getMessage() ?? '', 'username') ? 'username' : 'email';
            throw ValidationException::withMessages([$field => __('The :attribute has already been taken.', [
                'attribute' => $this->accountAttributes()[$field],
            ])]);
        }

        if (! $saved) {
            // Recorded outside the transaction, so the refusal is kept.
            app(AuditTrail::class)->record('user.email_change_refused', 'user', $account->id, $actor, 'failure');

            throw ValidationException::withMessages(['email' => __('Only the platform owner or the account holder can change the email of a privileged account.')]);
        }
    }

    /**
     * Which of these accounts have an email the actor may not change. Whoever controls the
     * address controls the password reset, so a privileged account's address is changed only
     * by its holder or the platform owner. Privileged means: holds a platform role or a branch
     * role, or is named in a maintainer or viewer list.
     *
     * @param  array<int, int>  $ids
     * @return list<int>
     */
    public static function emailLockedIds(User $actor, array $ids): array
    {
        if ($actor->id === config('role-permissions.owner_user_id')) {
            return [];
        }

        $ids = array_values(array_diff($ids, [$actor->id]));
        $listed = array_map('strval', array_merge(
            (array) config('accounts.maintainer_ids', []),
            (array) config('roles.maintainer_ids', []),
            (array) config('permissions.viewer_ids', []),
            (array) config('permissions.translation_maintainer_ids', []),
            (array) config('permissions.definition_maintainer_ids', []),
        ));

        $privileged = array_merge(
            array_filter($ids, fn (int $id): bool => in_array((string) $id, $listed, true)),
            DB::table('user_roles')->whereIn('user_id', $ids)->pluck('user_id')->all(),
            DB::table('user_branch_roles')
                ->join('user_branch_memberships', 'user_branch_memberships.id', '=', 'user_branch_roles.membership_id')
                ->whereIn('user_branch_memberships.user_id', $ids)
                ->pluck('user_branch_memberships.user_id')->all(),
        );

        return array_values(array_unique(array_map('intval', $privileged)));
    }

    public function setActive(User $actor, User $account, bool $active, ?string $permissionOverride = null): void
    {
        Gate::forUser($actor)->authorize($permissionOverride ?? $this->permission());
        $this->protectOwner($actor, $account);
        if (! $active && $actor->is($account)) {
            throw ValidationException::withMessages(['is_active' => __('You cannot deactivate your own account.')]);
        }

        DB::transaction(function () use ($actor, $account, $active, $permissionOverride): void {
            $actor = $this->lockMaintainer($actor, $account, $permissionOverride);
            $record = $this->locked($account);
            if ($record->is_active === $active) {
                return;
            }
            $this->authorizeStatusChange($actor, $record, $active);
            $before = UserChangeAudit::snapshot($record);

            $record->forceFill(['is_active' => $active, 'remember_token' => Str::random(60)])->saveOrFail();
            if (! $active) {
                app(SessionRevocation::class)->purge($record);
                // An unexpired reset link must not become usable again after reactivation.
                Password::broker()->deleteToken($record);
            }
            UserChangeAudit::record($this->audit($actor, $record, $active ? 'activated' : 'deactivated'), $before, $record);
        });
    }

    public function setTemporaryPassword(User $actor, User $account, string $password): void
    {
        Gate::forUser($actor)->authorize($this->permission());
        abort_unless($account->scope === $this->scope(), 404);
        $this->protectOwner($actor, $account);

        DB::transaction(function () use ($actor, $account, $password): void {
            $actor = $this->lockMaintainer($actor, $account);
            $record = $this->locked($account);
            $record->forceFill([
                'password' => $password,
                'password_change_required' => true,
                'remember_token' => Str::random(60),
            ])->saveOrFail();
            app(SessionRevocation::class)->purge($record);
            Password::broker()->deleteToken($record);
            app(AuditTrail::class)->record('user.temporary_password_set', 'user', $record->id, $actor);
        });
    }

    /**
     * Beyond the maintainer permission, only the platform owner may change the status of a
     * privileged account, or reactivate an account its holder closed.
     */
    private function authorizeStatusChange(User $actor, User $record, bool $active): void
    {
        if ($actor->id === config('role-permissions.owner_user_id')) {
            return;
        }

        // Privileged is the same test that protects the email address.
        if (self::emailLockedIds($actor, [$record->id]) !== []) {
            throw ValidationException::withMessages(['is_active' => __('Only the platform owner can change the status of a privileged account.')]);
        }

        if ($active && $this->closedByHolder($record)) {
            throw ValidationException::withMessages(['is_active' => __('Only the platform owner can reactivate an account that its holder closed.')]);
        }
    }

    /** Whether the latest closure or activation in the append-only audit log is a closure. */
    private function closedByHolder(User $account): bool
    {
        return DB::table('audit_logs')
            ->where('entity_type', 'user')
            ->where('entity_id', (string) $account->id)
            ->whereIn('action', ['user.account_closed', 'user.activated'])
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->value('action') === 'user.account_closed';
    }

    /** Only the configured platform owner may change the owner account, whoever else maintains accounts. */
    private function protectOwner(User $actor, User $account): void
    {
        abort_if($account->exists && $account->id === config('role-permissions.owner_user_id') && ! $actor->is($account), 403);
    }

    private function lockMaintainer(User $actor, User $account, ?string $permissionOverride = null): User
    {
        // Lock both accounts in ID order so maintenance between two maintainers cannot deadlock.
        $ids = $account->exists ? [$actor->id, $account->id] : [$actor->id];
        $maintainer = User::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->find($actor->id);
        abort_unless($maintainer instanceof User, 403);
        // A grant remembered earlier in this request may have been revoked since.
        app(PlatformAccess::class)->forget($maintainer);
        Gate::forUser($maintainer)->authorize($permissionOverride ?? $this->permission());

        return $maintainer;
    }

    private function locked(User $account): User
    {
        return User::query()->where('scope', $this->scope())->whereKey($account->id)->lockForUpdate()->firstOrFail();
    }

    private function audit(User $actor, User $account, string $action): string
    {
        return app(AuditTrail::class)->record('user.'.$action, 'user', $account->id, $actor);
    }
}
