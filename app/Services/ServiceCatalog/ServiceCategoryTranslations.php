<?php

namespace App\Services\ServiceCatalog;

use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Models\Services\ServiceCategory;
use App\Models\Users\User;
use App\Services\Access\PlatformAccess;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Table 42: save and remove a category's display name in one language. */
class ServiceCategoryTranslations
{
    public function __construct(private readonly AuditTrail $audit) {}

    public function save(User $actor, ServiceCategory $category, Locale $locale, string $name): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_SERVICE_CATEGORY_TRANSLATIONS);

        DB::transaction(function () use ($actor, $category, $locale, $name): void {
            $actor = $this->lockActor($actor);
            ServiceCategory::query()->lockForUpdate()->findOrFail($category->id);
            $locale = Locale::query()->lockForUpdate()->findOrFail($locale->code);
            if (! $locale->is_active) {
                throw ValidationException::withMessages(['locale_code' => __('Only enabled languages can have translations.')]);
            }

            $key = ['category_id' => $category->id, 'locale_code' => $locale->code];
            $previous = DB::table('service_category_translations')->where($key)->whereNull('deleted_at')->lockForUpdate()->value('display_name');
            if ($previous === $name) {
                return;
            }

            DB::table('service_category_translations')->upsert([[...$key, 'display_name' => $name, 'deleted_at' => null]], array_keys($key), ['display_name', 'deleted_at']);
            $this->record($actor, $previous === null ? 'created' : 'updated', $category, $locale, $previous, $name);
        });
    }

    public function remove(User $actor, ServiceCategory $category, Locale $locale): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_SERVICE_CATEGORY_TRANSLATIONS);

        DB::transaction(function () use ($actor, $category, $locale): void {
            $actor = $this->lockActor($actor);
            ServiceCategory::query()->lockForUpdate()->findOrFail($category->id);
            $key = ['category_id' => $category->id, 'locale_code' => $locale->code];
            $previous = DB::table('service_category_translations')->where($key)->whereNull('deleted_at')->lockForUpdate()->value('display_name');
            if ($previous !== null) {
                DB::table('service_category_translations')->where($key)->update(['deleted_at' => now()]);
                $this->record($actor, 'removed', $category, $locale, $previous, null);
            }
        });
    }

    private function record(User $actor, string $event, ServiceCategory $category, Locale $locale, ?string $old, ?string $new): void
    {
        $logId = $this->audit->record('service_category.translation_'.$event, 'service_category_translation', $category->id.':'.$locale->code, $actor);
        $this->audit->recordChanges($logId, ['display_name' => [$old, $new]]);
    }

    /** The actor is re-read under lock, so a permission removed a moment ago is honoured. */
    private function lockActor(User $actor): User
    {
        $current = User::query()->lockForUpdate()->find($actor->id);
        abort_unless($current instanceof User, 403);
        app(PlatformAccess::class)->forget($current);
        Gate::forUser($current)->authorize(Permission::MANAGE_SERVICE_CATEGORY_TRANSLATIONS);

        return $current;
    }
}
