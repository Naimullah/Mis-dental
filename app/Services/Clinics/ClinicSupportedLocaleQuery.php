<?php

namespace App\Services\Clinics;

use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ClinicSupportedLocaleQuery
{
    /** @return array<string, mixed> */
    public function filters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'state' => ['sometimes', Rule::in(['all', 'enabled', 'disabled', 'available', 'default'])],
            'sort' => ['sometimes', Rule::in(['code', 'name'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
        ]) + ['q' => '', 'state' => 'all', 'sort' => 'code', 'direction' => 'asc'];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<array-key, covariant array<string, mixed>>
     */
    public function paginate(Clinic $clinic, array $filters, ?ClinicBranch $branch = null): LengthAwarePaginator
    {
        $query = DB::table('locales')->leftJoin('clinic_supported_locales as membership', function (JoinClause $join) use ($clinic): void {
            $join->on('locales.code', '=', 'membership.locale_code')->where('membership.clinic_id', $clinic->id);
        });

        if (filled($filters['q'] ?? null)) {
            $search = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(LOWER(locales.code) LIKE ? ESCAPE '!' OR LOWER(locales.english_name) LIKE ? ESCAPE '!' OR LOWER(locales.native_name) LIKE ? ESCAPE '!')",
                [$search, $search, $search]);
        }

        if ($branch !== null) {
            $effectiveDefault = $branch->default_locale_code ?? $clinic->default_locale_code;
            $query->whereNotNull('membership.locale_code')
                ->leftJoin('branch_supported_locales as branch_override', function (JoinClause $join) use ($branch): void {
                    $join->on('branch_override.locale_code', '=', 'membership.locale_code')
                        ->on('branch_override.clinic_id', '=', 'membership.clinic_id')
                        ->where('branch_override.branch_id', $branch->id);
                });
            $enabled = '(locales.is_active AND membership.is_enabled AND COALESCE(branch_override.is_enabled, TRUE))';
            match ($filters['state']) {
                'enabled' => $query->whereRaw($enabled),
                'disabled' => $query->whereRaw("NOT {$enabled}"),
                'available' => $query->whereNull('branch_override.locale_code')->whereRaw($enabled),
                'default' => $query->where('locales.code', $effectiveDefault),
                default => null,
            };

            $column = $filters['sort'] === 'name' ? 'locales.english_name' : 'locales.code';

            return $query->select('locales.code', 'locales.english_name', 'locales.native_name', 'membership.is_enabled as clinic_enabled',
                'locales.is_active', 'branch_override.is_enabled as override_enabled')
                ->selectRaw("{$enabled} as effective_enabled")
                ->orderBy($column, $filters['direction'])->orderBy('locales.code')->paginate(20)->withQueryString()
                ->through(function (object $record) use ($effectiveDefault): array {
                    $row = (array) $record;

                    return [
                        'code' => $row['code'],
                        'name' => $row['native_name'] ?: $row['english_name'],
                        'is_active' => (bool) $row['is_active'],
                        'is_enabled' => (bool) $row['effective_enabled'],
                        'is_default' => $row['code'] === $effectiveDefault,
                        'clinic_enabled' => (bool) $row['clinic_enabled'],
                        'override_enabled' => $row['override_enabled'] === null ? null : (bool) $row['override_enabled'],
                    ];
                });
        }

        match ($filters['state']) {
            'enabled' => $query->where('membership.is_enabled', true),
            'disabled' => $query->where('membership.is_enabled', false),
            'available' => $query->whereNull('membership.locale_code')->where('locales.is_active', true),
            'default' => $query->where('membership.is_default', true),
            default => null,
        };

        $column = $filters['sort'] === 'name' ? 'locales.english_name' : 'locales.code';

        return $query->orderBy($column, $filters['direction'])->orderBy('locales.code')
            ->paginate(20, ['locales.code', 'locales.english_name', 'locales.native_name', 'locales.is_active',
                'membership.is_enabled', 'membership.is_default', 'membership.created_at'])
            ->withQueryString()
            ->through(function (object $record): array {
                $row = (array) $record;

                return [
                    'code' => $row['code'],
                    'name' => $row['native_name'] ?: $row['english_name'],
                    'is_active' => (bool) $row['is_active'],
                    'is_enabled' => $row['is_enabled'] === null ? null : (bool) $row['is_enabled'],
                    'is_default' => (bool) $row['is_default'],
                ];
            });
    }
}
