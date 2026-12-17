<?php

namespace App\Services\Clinics;

use App\Enums\BranchStatus;
use App\Models\Branches\ClinicBranch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Branch list of one clinic for platform administrators. */
class BranchQuery
{
    public const SORTS = ['code', 'name', 'status', 'created_at'];

    public const PER_PAGE = [10, 25, 50, 100];

    /** @return array{q: string, status: string, sort: string, dir: string, per_page: int} */
    public function filters(Request $request): array
    {
        $q = $request->query('q');
        $status = $request->query('status');
        $sort = $request->query('sort');
        $perPage = filter_var($request->query('per_page'), FILTER_VALIDATE_INT);

        return [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'status' => in_array($status, BranchStatus::values(), true) ? $status : 'all',
            'sort' => in_array($sort, self::SORTS, true) ? $sort : 'name',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
            'per_page' => in_array($perPage, self::PER_PAGE, true) ? $perPage : 25,
        ];
    }

    /**
     * @param  array{q: string, status: string, sort: string, dir: string}  $filters
     * @return Builder<ClinicBranch>
     */
    public function build(int $clinicId, array $filters, ?string $locale = null): Builder
    {
        $query = ClinicBranch::query()->where('clinic_branches.clinic_id', $clinicId);
        $name = 'COALESCE(interface_translation.display_name, default_translation.display_name, clinic_branches.name)';
        if ($locale !== null) {
            $activeLocales = DB::table('locales')->select('code')->where('is_active', true);
            $query->select('clinic_branches.*')
                ->leftJoin('branch_translations as interface_translation', fn (JoinClause $join) => $join
                    ->on('interface_translation.branch_id', '=', 'clinic_branches.id')
                    ->on('interface_translation.clinic_id', '=', 'clinic_branches.clinic_id')
                    ->where('interface_translation.locale_code', $locale)
                    ->whereIn('interface_translation.locale_code', $activeLocales)
                    ->whereNull('interface_translation.deleted_at'))
                ->leftJoin('branch_translations as default_translation', fn (JoinClause $join) => $join
                    ->on('default_translation.branch_id', '=', 'clinic_branches.id')
                    ->on('default_translation.clinic_id', '=', 'clinic_branches.clinic_id')
                    ->on('default_translation.locale_code', '=', 'clinic_branches.default_locale_code')
                    ->whereIn('default_translation.locale_code', $activeLocales)
                    ->whereNull('default_translation.deleted_at'))
                ->selectRaw("{$name} AS localized_name")
                ->selectRaw('CASE WHEN interface_translation.display_name IS NOT NULL THEN interface_translation.public_description ELSE default_translation.public_description END AS public_description');
        }

        if ($filters['q'] !== '') {
            $term = '%'.addcslashes($filters['q'], '\\%_').'%';
            $query->where(function (Builder $where) use ($term, $locale, $name): void {
                $where->whereRaw("LOWER(clinic_branches.code) LIKE LOWER(?) ESCAPE '\\'", [$term])
                    ->orWhereRaw("LOWER(clinic_branches.name) LIKE LOWER(?) ESCAPE '\\'", [$term]);
                if ($locale !== null) {
                    $where->orWhereRaw("LOWER({$name}) LIKE LOWER(?) ESCAPE '\\'", [$term]);
                }
            });
        }

        if ($filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }

        $sort = $locale !== null && $filters['sort'] === 'name' ? 'localized_name' : 'clinic_branches.'.$filters['sort'];

        return $query->orderBy($sort, $filters['dir'])->orderBy('clinic_branches.id');
    }
}
