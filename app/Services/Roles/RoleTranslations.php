<?php

namespace App\Services\Roles;

use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Models\Roles\Role;
use App\Models\Roles\RoleTranslation;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Support\InterfaceLocales;
use App\Support\SafeText;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class RoleTranslations
{
    /** @param array<string, mixed> $input */
    public function save(User $actor, Role $role, Locale $locale, array $input): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_ROLES);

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

        DB::transaction(function () use ($actor, $role, $locale, $attributes): void {
            Role::query()->whereNull('clinic_id')->lockForUpdate()->findOrFail($role->id);
            $language = Locale::query()->lockForUpdate()->findOrFail($locale->code);
            if (! $language->is_active) {
                throw ValidationException::withMessages(['locale_code' => __('Only enabled languages can have translations.')]);
            }

            $description = $attributes['description'] ?? '';
            DB::table('role_translations')->upsert([[
                'role_id' => $role->id,
                'locale_code' => $language->code,
                'display_name' => $attributes['display_name'],
                'description' => $description === '' ? null : $description,
                'deleted_at' => null,
            ]], ['role_id', 'locale_code'], ['display_name', 'description', 'deleted_at']);
            app(AuditTrail::class)->record('role.translation_saved', 'role', $role->id, $actor);
        }, attempts: 3);
    }

    public function remove(User $actor, Role $role, Locale $locale): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_ROLES);

        DB::transaction(function () use ($actor, $role, $locale): void {
            Role::query()->whereNull('clinic_id')->lockForUpdate()->findOrFail($role->id);
            if ($role->translations()->where('locale_code', $locale->code)->delete() > 0) {
                app(AuditTrail::class)->record('role.translation_removed', 'role', $role->id, $actor);
            }
        }, attempts: 3);
    }

    /** @param list<string> $activeCodes */
    public function preferred(Role $role, string $locale, array $activeCodes): ?RoleTranslation
    {
        $available = $role->translations->whereInStrict('locale_code', $activeCodes)->keyBy('locale_code');

        foreach (app(InterfaceLocales::class)->chain($locale) as $code) {
            if ($translation = $available->get($code)) {
                return $translation;
            }
        }

        return null;
    }
}
