<?php

namespace App\Services\Clinics;

use App\Enums\ClinicFacilityType;
use App\Enums\ClinicOwnershipType;
use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Clinic list for platform administrators; shared by the page and its exports. */
class ClinicQuery
{
    public const SORTS = ['code', 'name', 'status', 'created_at'];

    public const PER_PAGE = [10, 25, 50, 100];

    /** @return array{q: string, status: string, facility_type: string, ownership_type: string, sort: string, dir: string, per_page: int} */
    public function filters(Request $request): array
    {
        $q = $request->query('q');
        $status = $request->query('status');
        $facility = $request->query('facility_type');
        $ownership = $request->query('ownership_type');
        $sort = $request->query('sort');
        $perPage = filter_var($request->query('per_page'), FILTER_VALIDATE_INT);

        return [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'status' => in_array($status, ClinicStatus::values(), true) ? $status : 'all',
            'facility_type' => in_array($facility, ClinicFacilityType::values(), true) ? $facility : 'all',
            'ownership_type' => in_array($ownership, ClinicOwnershipType::values(), true) ? $ownership : 'all',
            'sort' => in_array($sort, self::SORTS, true) ? $sort : 'name',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
            'per_page' => in_array($perPage, self::PER_PAGE, true) ? $perPage : 25,
        ];
    }

    /**
     * @param  array{q: string, status: string, facility_type: string, ownership_type: string, sort: string, dir: string}  $filters
     * @return Builder<Clinic>
     */
    public function build(array $filters, ?string $displayLocale = null): Builder
    {
        $query = Clinic::query();
        $displayName = 'COALESCE(interface_translation.display_name, default_translation.display_name, clinics.name)';
        if ($displayLocale !== null) {
            $active = DB::table('locales')->select('code')->where('is_active', true);
            $query->select('clinics.*')
                ->leftJoin('clinic_translations as interface_translation', fn (JoinClause $join) => $join
                    ->on('interface_translation.clinic_id', '=', 'clinics.id')
                    ->where('interface_translation.locale_code', $displayLocale)
                    ->whereIn('interface_translation.locale_code', $active)
                    ->whereNull('interface_translation.deleted_at'))
                ->leftJoin('clinic_translations as default_translation', fn (JoinClause $join) => $join
                    ->on('default_translation.clinic_id', '=', 'clinics.id')
                    ->on('default_translation.locale_code', '=', 'clinics.default_locale_code')
                    ->whereIn('default_translation.locale_code', $active)
                    ->whereNull('default_translation.deleted_at'))
                ->selectRaw("{$displayName} AS localized_name")
                ->selectRaw('CASE WHEN interface_translation.display_name IS NOT NULL THEN interface_translation.public_description ELSE default_translation.public_description END AS public_description');
        }

        if ($filters['q'] !== '') {
            $term = '%'.addcslashes(mb_strtolower($filters['q']), '\\%_').'%';
            $query->where(function (Builder $where) use ($term, $displayLocale, $displayName): void {
                $where->whereRaw("LOWER(clinics.code) LIKE ? ESCAPE '\\'", [$term])
                    ->orWhereRaw("LOWER(clinics.name) LIKE ? ESCAPE '\\'", [$term])
                    ->orWhereRaw("LOWER(clinics.short_name) LIKE ? ESCAPE '\\'", [$term]);
                if ($displayLocale !== null) {
                    $where->orWhereRaw("LOWER({$displayName}) LIKE ? ESCAPE '\\'", [$term]);
                }
            });
        }

        foreach (['status', 'facility_type', 'ownership_type'] as $field) {
            if ($filters[$field] !== 'all') {
                $query->where($field, $filters[$field]);
            }
        }

        $sort = $displayLocale !== null && $filters['sort'] === 'name' ? 'localized_name' : 'clinics.'.$filters['sort'];

        return $query->orderBy($sort, $filters['dir'])->orderBy('clinics.id');
    }
}
