<?php

namespace App\Services\Permissions;

use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\PlatformAccess;
use App\Services\Audit\AuditTrail;
use App\Support\SafeText;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class PermissionTranslations
{
    public const DISPLAY_NAME_LIMIT = 120;

    /** @param array<string, mixed> $input */
    public function save(Permission $permission, Locale $locale, array $input, User $actor): void
    {
        $this->write($permission, $locale, $actor, fn () => $this->saveTranslation($permission, $locale, $input, $actor));
    }

    private function saveTranslation(Permission $permission, Locale $locale, array $input, User $actor): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_TRANSLATIONS);

        if (is_string($input['display_name'] ?? null)) {
            $input['display_name'] = SafeText::normalize($input['display_name']);
        }
        if (is_string($input['description'] ?? null)) {
            $input['description'] = SafeText::normalize(str_replace(["\r\n", "\r"], "\n", $input['description']));
        }

        $attributes = Validator::make($input, [
            'display_name' => ['bail', 'required', 'string', 'max:'.self::DISPLAY_NAME_LIMIT, SafeText::rule()],
            ...array_fill_keys(['permission_id', 'locale_code', 'id', 'code', 'sensitivity'], ['missing']),
            'description' => ['nullable', 'string', 'max:4000', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && ($problem = SafeText::problem(str_replace("\n", '', $value))) !== null) {
                    $fail($problem);
                }
            }],
        ])->validate();

        DB::transaction(function () use ($permission, $locale, $attributes, $actor): void {
            $actor = $this->lockMaintainer($actor);
            Permission::query()->whereKey($permission->id)->lockForUpdate()->firstOrFail();
            $language = Locale::query()->whereKey($locale->code)->lockForUpdate()->firstOrFail();
            if (! $language->is_active) {
                throw ValidationException::withMessages(['locale_code' => __('Only enabled languages can have translations.')]);
            }

            $identity = ['permission_id' => $permission->id, 'locale_code' => $language->code];
            $values = [
                'display_name' => $attributes['display_name'],
                'description' => ($attributes['description'] ?? '') === '' ? null : $attributes['description'],
            ];
            $before = (array) DB::table('permission_translations')->where($identity)->whereNull('deleted_at')->first(['display_name', 'description']);
            if ($before === $values) {
                return;
            }
            DB::table('permission_translations')->upsert([$identity + $values + ['deleted_at' => null]], ['permission_id', 'locale_code'], ['display_name', 'description', 'deleted_at']);
            $this->audit($actor, $permission, $language, 'saved', $before, $values);
        });
    }

    public function remove(Permission $permission, Locale $locale, User $actor): void
    {
        $this->write($permission, $locale, $actor, fn () => $this->removeTranslation($permission, $locale, $actor));
    }

    private function removeTranslation(Permission $permission, Locale $locale, User $actor): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_TRANSLATIONS);

        DB::transaction(function () use ($permission, $locale, $actor): void {
            $actor = $this->lockMaintainer($actor);
            Permission::query()->whereKey($permission->id)->lockForUpdate()->firstOrFail();
            $query = DB::table('permission_translations')->where('permission_id', $permission->id)->where('locale_code', $locale->code)->whereNull('deleted_at');
            $before = (array) $query->first(['display_name', 'description']);
            if ($query->update(['deleted_at' => now()]) > 0) {
                $this->audit($actor, $permission, $locale, 'removed', $before, []);
            }
        });
    }

    private function write(Permission $permission, Locale $locale, User $actor, Closure $operation): void
    {
        try {
            $operation();
        } catch (AuthorizationException $exception) {
            $this->refused($actor, $permission, $locale, 'unauthorized');
            throw $exception;
        } catch (ValidationException $exception) {
            $reason = match (true) {
                array_intersect(['permission_id', 'id', 'code', 'sensitivity'], array_keys($exception->errors())) !== [] => 'protected_parent',
                isset($exception->errors()['locale_code']) => 'locale_refused',
                default => 'invalid_translation',
            };
            $this->refused($actor, $permission, $locale, $reason);
            throw $exception;
        }
    }

    public function refused(User $actor, Permission $permission, Locale $locale, string $reason): void
    {
        DB::transaction(function () use ($actor, $permission, $locale, $reason): void {
            $trail = app(AuditTrail::class);
            $id = $trail->record('permission.translation_refused', 'permission_translation', $permission->id.':'.$locale->code, $actor, 'failure');
            if (Schema::hasTable('audit_log_changes')) {
                $trail->recordChanges($id, ['reason' => [null, $reason]]);
            }
        });
    }

    private function audit(User $actor, Permission $permission, Locale $locale, string $operation, array $before, array $after): void
    {
        $trail = app(AuditTrail::class);
        $id = $trail->record('permission.translation_'.$operation, 'permission_translation', $permission->id.':'.$locale->code, $actor);
        if (Schema::hasTable('audit_log_changes')) {
            $trail->recordChanges($id, [
                'display_name' => [$before['display_name'] ?? null, $after['display_name'] ?? null],
                'description' => [$before['description'] ?? null, $after['description'] ?? null],
            ]);
        }
    }

    private function lockMaintainer(User $actor): User
    {
        $maintainer = User::query()->lockForUpdate()->find($actor->id);
        abort_unless($maintainer instanceof User, 403);
        app(PlatformAccess::class)->forget($maintainer);
        Gate::forUser($maintainer)->authorize(Permission::MANAGE_TRANSLATIONS);

        return $maintainer;
    }
}
