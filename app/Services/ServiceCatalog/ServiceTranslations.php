<?php

namespace App\Services\ServiceCatalog;

use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Models\Services\Service;
use App\Models\Users\User;
use App\Services\Access\PlatformAccess;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Table 44: save and remove a service's display name and description in one language. */
class ServiceTranslations
{
    public function __construct(private readonly AuditTrail $audit) {}

    public function save(User $actor, Service $service, Locale $locale, string $name, ?string $description): void
    {
        $this->write($actor, function (User $actor) use ($service, $locale, $name, $description): void {
            $locale = Locale::query()->lockForUpdate()->findOrFail($locale->code);
            if (! $locale->is_active) {
                throw ValidationException::withMessages(['locale_code' => __('Only enabled languages can have translations.')]);
            }

            $key = ['service_id' => $service->id, 'locale_code' => $locale->code];
            $previous = DB::table('service_translations')->where($key)->whereNull('deleted_at')->lockForUpdate()->first();
            $values = ['display_name' => $name, 'description' => $description];
            $changes = $this->changes((array) $previous, $values);
            if ($changes === []) {
                return;
            }

            DB::table('service_translations')->upsert([[...$key, ...$values, 'deleted_at' => null]], array_keys($key), [...array_keys($values), 'deleted_at']);
            $this->record($actor, $previous === null ? 'created' : 'updated', $service, $locale, $changes);
        });
    }

    public function remove(User $actor, Service $service, Locale $locale): void
    {
        $this->write($actor, function (User $actor) use ($service, $locale): void {
            $key = ['service_id' => $service->id, 'locale_code' => $locale->code];
            $previous = DB::table('service_translations')->where($key)->whereNull('deleted_at')->lockForUpdate()->first();
            if ($previous !== null) {
                DB::table('service_translations')->where($key)->update(['deleted_at' => now()]);
                $changes = $this->changes((array) $previous, ['display_name' => null, 'description' => null]);
                $this->record($actor, 'removed', $service, $locale, $changes);
            }
        });
    }

    /** The actor is re-read under lock, so a permission removed a moment ago is honoured. */
    private function write(User $actor, callable $operation): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_SERVICE_TRANSLATIONS);

        DB::transaction(function () use ($actor, $operation): void {
            $current = User::query()->lockForUpdate()->find($actor->id);
            abort_unless($current instanceof User, 403);
            app(PlatformAccess::class)->forget($current);
            Gate::forUser($current)->authorize(Permission::MANAGE_SERVICE_TRANSLATIONS);

            $operation($current);
        });
    }

    /** @return array<string, array{0: ?string, 1: ?string}> */
    private function changes(array $previous, array $values): array
    {
        $changes = [];
        foreach ($values as $field => $new) {
            $old = $previous[$field] ?? null;
            if ($old !== $new) {
                $changes[$field] = [$old, $new];
            }
        }

        return $changes;
    }

    private function record(User $actor, string $event, Service $service, Locale $locale, array $changes): void
    {
        $logId = $this->audit->record('service.translation_'.$event, 'service_translation', $service->id.':'.$locale->code, $actor);
        $this->audit->recordChanges($logId, $changes);
    }
}
