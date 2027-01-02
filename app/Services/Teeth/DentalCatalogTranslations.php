<?php

namespace App\Services\Teeth;

use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Models\Teeth\Tooth;
use App\Models\Teeth\ToothSurface;
use App\Models\Teeth\ToothNumberingSystem;
use App\Models\Users\User;
use App\Services\Access\PlatformAccess;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class DentalCatalogTranslations
{
    public function __construct(private readonly AuditTrail $audit) {}

    public function save(Tooth|ToothNumberingSystem|ToothSurface $record, Locale $locale, string $name, User $actor, ?string $expected = null): void
    {
        $permission = $this->permission($record);
        Gate::forUser($actor)->authorize($permission);

        DB::transaction(function () use ($record, $locale, $name, $actor, $permission, $expected): void {
            $actor = $this->lockActor($actor, $permission);
            $record->newQuery()->lockForUpdate()->findOrFail($record->getKey());
            $locale = Locale::query()->lockForUpdate()->findOrFail($locale->code);
            if (! $locale->is_active) {
                throw ValidationException::withMessages(['locale_code' => __('Only enabled languages can have translations.')]);
            }

            $relation = $record->translations();
            $table = $relation->getRelated()->getTable();
            $key = [$relation->getForeignKeyName() => $record->getKey(), 'locale_code' => $locale->code];
            $previous = DB::table($table)->where($key)->whereNull('deleted_at')->value('display_name');
            if ($expected !== null && ($previous ?? '') !== $expected) {
                throw ValidationException::withMessages(['display_name' => __('Translation changed. Reload and retry.')]);
            }
            if ($previous === $name) {
                return;
            }

            DB::table($table)->upsert([[...$key, 'display_name' => $name, 'deleted_at' => null]], array_keys($key), ['display_name', 'deleted_at']);
            $this->auditChange($previous === null ? 'created' : 'updated', $record, $locale, $actor);
        });
    }

    public function remove(Tooth|ToothNumberingSystem|ToothSurface $record, Locale $locale, User $actor): void
    {
        $permission = $this->permission($record);
        Gate::forUser($actor)->authorize($permission);

        DB::transaction(function () use ($record, $locale, $actor, $permission): void {
            $actor = $this->lockActor($actor, $permission);
            $record->newQuery()->lockForUpdate()->findOrFail($record->getKey());
            $deleted = $record->translations()->where('locale_code', $locale->code)->delete();
            if ($deleted > 0) {
                $this->auditChange('removed', $record, $locale, $actor);
            }
        });
    }

    private function permission(Tooth|ToothNumberingSystem|ToothSurface $record): string
    {
        if ($record instanceof ToothSurface) {
            return Permission::MANAGE_SURFACE_TRANSLATIONS;
        }

        return $record instanceof Tooth ? Permission::MANAGE_TOOTH_TRANSLATIONS : Permission::MANAGE_TOOTH_NUMBERING_TRANSLATIONS;
    }

    private function auditChange(string $action, Tooth|ToothNumberingSystem|ToothSurface $record, Locale $locale, User $actor): void
    {
        $entity = match (true) {
            $record instanceof Tooth => 'tooth',
            $record instanceof ToothSurface => 'tooth_surface',
            default => 'tooth_numbering_system',
        };
        $this->audit->record($entity.'.translation_'.$action, $entity.'_translation', $record->getKey().':'.$locale->code, $actor);
    }

    private function lockActor(User $actor, string $permission): User
    {
        $current = User::query()->lockForUpdate()->find($actor->id);
        abort_unless($current instanceof User, 403);
        app(PlatformAccess::class)->forget($current);
        Gate::forUser($current)->authorize($permission);

        return $current;
    }
}
