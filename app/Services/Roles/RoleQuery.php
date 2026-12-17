<?php

namespace App\Services\Roles;

use App\Models\Roles\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Roles list for platform administrators: platform roles, clinic templates and clinics' own roles. */
class RoleQuery
{
    public const SORTS = ['name', 'code', 'scope'];

    public const PER_PAGE = [10, 25, 50, 100];

    /** @return array{q: string, scope: string, kind: string, sort: string, dir: 'asc'|'desc', per_page: int} */
    public function filters(Request $request): array
    {
        $q = $request->query('q');
        $scope = $request->query('scope');
        $kind = $request->query('kind');
        $sort = $request->query('sort');
        $perPage = filter_var($request->query('per_page'), FILTER_VALIDATE_INT);

        return [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'scope' => in_array($scope, Role::SCOPES, true) ? $scope : 'all',
            'kind' => in_array($kind, ['system', 'custom'], true) ? $kind : 'all',
            'sort' => in_array($sort, self::SORTS, true) ? $sort : 'name',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
            'per_page' => in_array($perPage, self::PER_PAGE, true) ? $perPage : 25,
        ];
    }

    /**
     * @param  array{q: string, scope: string, kind: string, sort: string, dir: 'asc'|'desc'}  $filters
     * @param  list<string>  $activeLocales
     * @return Builder<Role>
     */
    public function build(array $filters, string $locale = '', array $activeLocales = []): Builder
    {
        // Clinic custom roles are listed too: they are created and renamed from this page.
        $query = Role::query()
            ->select('roles.*')
            ->selectSub(DB::table('role_permissions')->whereColumn('role_permissions.role_id', 'roles.id')->selectRaw('COUNT(*)'), 'permission_count')
            ->selectSub(DB::table('user_roles')->whereColumn('user_roles.role_id', 'roles.id')->selectRaw('COUNT(*)'), 'platform_user_count')
            ->selectSub(DB::table('user_branch_roles')->whereColumn('user_branch_roles.role_id', 'roles.id')->selectRaw('COUNT(*)'), 'branch_assignment_count');

        if ($locale !== '') {
            $query->whereHas('translations', fn (Builder $translations) => $translations->where('locale_code', $locale));
        }

        if ($filters['q'] !== '') {
            $term = '%'.addcslashes($filters['q'], '\\%_').'%';
            $query->where(fn (Builder $where) => $where
                ->whereRaw("LOWER(code) LIKE LOWER(?) ESCAPE '\\'", [$term])
                ->orWhereRaw("LOWER(name) LIKE LOWER(?) ESCAPE '\\'", [$term])
                ->orWhereHas('translations', fn (Builder $translations) => $translations
                    ->whereIn('locale_code', $locale === '' ? $activeLocales : [$locale])
                    ->whereRaw("LOWER(display_name) LIKE LOWER(?) ESCAPE '\\'", [$term])));
        }

        if ($filters['scope'] !== 'all') {
            $query->where('scope', $filters['scope']);
        }

        if ($filters['kind'] !== 'all') {
            $query->where('is_system', $filters['kind'] === 'system');
        }

        return $query->orderBy($filters['sort'], $filters['dir'])->orderBy('code')->orderBy('id');
    }
}
