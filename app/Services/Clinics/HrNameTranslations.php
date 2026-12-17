<?php

namespace App\Services\Clinics;

use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** T05.09 and T05.10: translated department names and position titles of one clinic. */
class HrNameTranslations
{
    public const TYPES = [
        'department' => [
            'table' => 'department_translations', 'key' => 'department_id', 'parent' => 'departments', 'column' => 'name',
            'manage' => Permission::MANAGE_DEPARTMENT_TRANSLATIONS,
        ],
        'position' => [
            'table' => 'position_translations', 'key' => 'position_id', 'parent' => 'positions', 'column' => 'title',
            'manage' => Permission::MANAGE_POSITION_TRANSLATIONS,
        ],
    ];

    public function __construct(private readonly AuditTrail $audit) {}

    /** The translated name in the given language, or null so the original is shown. */
    public static function localized(string $type, string $locale): Builder
    {
        ['table' => $table, 'key' => $key, 'parent' => $parent] = self::TYPES[$type];

        return DB::table($table)->select('display_name')
            ->whereColumn("{$table}.{$key}", "{$parent}.id")->where("{$table}.locale_code", $locale)->whereNull("{$table}.deleted_at")->limit(1);
    }

    public function filters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'locale' => ['nullable', 'string', 'max:20'],
            'sort' => ['sometimes', Rule::in(['locale_code', 'display_name'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
        ]) + ['q' => null, 'locale' => null, 'sort' => 'locale_code', 'direction' => 'asc'];
    }

    public function paginate(string $type, int $id, array $filters): LengthAwarePaginator
    {
        ['table' => $table, 'key' => $key] = self::TYPES[$type];
        $query = DB::table($table)->where($key, $id)->whereNull('deleted_at')->select('locale_code', 'display_name');
        if (filled($filters['q'])) {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("LOWER(display_name) LIKE ? ESCAPE '!'", [$term]);
        }
        if ($filters['locale'] !== null) {
            $query->where('locale_code', $filters['locale']);
        }

        return $query->orderBy($filters['sort'], $filters['direction'])->orderBy('locale_code')->paginate(20)->withQueryString();
    }

    public function save(User $actor, Clinic $clinic, string $type, int $id, string $locale, string $name): void
    {
        $this->write($actor, $clinic, $type, $id, function (Clinic $clinic, array $config) use ($actor, $type, $id, $locale, $name): void {
            $enabled = DB::table('clinic_supported_locales as c')->join('locales as l', 'l.code', '=', 'c.locale_code')
                ->where(['c.clinic_id' => $clinic->id, 'c.locale_code' => $locale, 'c.is_enabled' => true, 'l.is_active' => true])->exists();
            if (! $enabled) {
                throw ValidationException::withMessages(['locale_code' => __('Choose a language enabled for this clinic.')]);
            }

            $where = ['clinic_id' => $clinic->id, $config['key'] => $id, 'locale_code' => $locale];
            $previous = DB::table($config['table'])->where($where)->whereNull('deleted_at')->value('display_name');
            if ($previous === $name) {
                return;
            }
            DB::table($config['table'])->updateOrInsert($where, ['display_name' => $name, 'deleted_at' => null]);
            $this->record($previous === null ? 'created' : 'updated', $actor, $clinic, $type, $id, $locale);
        });
    }

    public function remove(User $actor, Clinic $clinic, string $type, int $id, string $locale): void
    {
        $this->write($actor, $clinic, $type, $id, function (Clinic $clinic, array $config) use ($actor, $type, $id, $locale): void {
            if (DB::table($config['table'])->where([$config['key'] => $id, 'locale_code' => $locale])->whereNull('deleted_at')->update(['deleted_at' => now()]) > 0) {
                $this->record('removed', $actor, $clinic, $type, $id, $locale);
            }
        });
    }

    private function write(User $actor, Clinic $clinic, string $type, int $id, callable $operation): void
    {
        $config = self::TYPES[$type];
        Gate::forUser($actor)->authorize($config['manage']);

        DB::transaction(function () use ($clinic, $config, $id, $operation): void {
            $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
            if ($clinic->status === ClinicStatus::Closed) {
                throw ValidationException::withMessages(['display_name' => __('A closed clinic cannot be changed.')]);
            }
            abort_unless(DB::table($config['parent'])->where(['clinic_id' => $clinic->id, 'id' => $id])->exists(), 404);
            $operation($clinic, $config);
        });
    }

    private function record(string $event, User $actor, Clinic $clinic, string $type, int $id, string $locale): void
    {
        $this->audit->record("clinic.{$type}_translation_{$event}", "{$type}_translation", $id.':'.$locale, $actor, clinicId: $clinic->id);
    }
}
