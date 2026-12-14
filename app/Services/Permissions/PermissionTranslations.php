<?php

namespace App\Services\Permissions;

use App\Models\Locale;
use App\Models\Permission;
use App\Models\User;
use App\Services\Access\PlatformAccess;
use App\Services\Audit\AuditTrail;
use App\Support\SafeText;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class PermissionTranslations
{
    /** @param array<string, mixed> $input */
    public function save(Permission $permission, Locale $locale, array $input, User $actor): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_TRANSLATIONS);

        if (is_string($input['display_name'] ?? null)) {
            $input['display_name'] = SafeText::normalize($input['display_name']);
        }
        if (is_string($input['description'] ?? null)) {
            $input['description'] = SafeText::normalize(str_replace(["\r\n", "\r"], "\n", $input['description']));
        }

        $attributes = Validator::make($input, [
            'display_name' => ['bail', 'required', 'string', 'max:160', SafeText::rule()],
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

            $description = $attributes['description'] ?? '';
            DB::table('permission_translations')->upsert([[
                'permission_id' => $permission->id,
                'locale_code' => $language->code,
                'display_name' => $attributes['display_name'],
                'description' => $description === '' ? null : $description,
            ]], ['permission_id', 'locale_code'], ['display_name', 'description']);
            app(AuditTrail::class)->record('permission.translation_saved', 'permission', $permission->id, $actor);
        });
    }

    public function remove(Permission $permission, Locale $locale, User $actor): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_TRANSLATIONS);

        DB::transaction(function () use ($permission, $locale, $actor): void {
            $actor = $this->lockMaintainer($actor);
            Permission::query()->whereKey($permission->id)->lockForUpdate()->firstOrFail();
            $deleted = DB::table('permission_translations')->where('permission_id', $permission->id)
                ->where('locale_code', $locale->code)->delete();
            if ($deleted > 0) {
                app(AuditTrail::class)->record('permission.translation_removed', 'permission', $permission->id, $actor);
            }
        });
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
