<?php

namespace App\Services\Clinics;

use App\Enums\ClinicLicenseStatus;
use App\Models\ClinicLicense;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;

class ClinicLicenseQuery
{
    public const SORTS = ['expires_on', 'issued_on', 'license_number', 'verification_status'];

    public const EXPIRY = ['expired', 'expiring', 'valid'];

    public const EXPIRING_DAYS = 90;

    public function filters(Request $request): array
    {
        $search = $request->query('q');
        $status = $request->query('status');
        $expiry = $request->query('expiry');
        $sort = $request->query('sort');
        $size = filter_var($request->query('per_page'), FILTER_VALIDATE_INT);
        $positive = ['options' => ['min_range' => 1]];

        return [
            'q' => is_string($search) ? mb_substr(trim($search), 0, 120) : '',
            'status' => is_string($status) ? ClinicLicenseStatus::tryFrom($status)?->value ?? '' : '',
            'expiry' => in_array($expiry, self::EXPIRY, true) ? $expiry : '',
            'clinic' => filter_var($request->query('clinic'), FILTER_VALIDATE_INT, $positive) ?: '',
            'type' => filter_var($request->query('type'), FILTER_VALIDATE_INT, $positive) ?: '',
            'sort' => in_array($sort, self::SORTS, true) ? $sort : 'expires_on',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
            'per_page' => in_array($size, [10, 25, 50], true) ? $size : 25,
        ];
    }

    public function paginate(array $filters, string $locale): LengthAwarePaginator
    {
        $today = today()->toDateString();
        $soon = today()->addDays(self::EXPIRING_DAYS)->toDateString();
        $query = ClinicLicense::query()
            ->with(['clinic:id,name,status', 'legalEntity:id,legal_name'])
            ->select('clinic_licenses.*')
            ->selectRaw(
                'COALESCE((SELECT display_name FROM license_type_translations t WHERE t.license_type_id = clinic_licenses.license_type_id AND t.locale_code = ?), (SELECT name FROM license_types WHERE id = clinic_licenses.license_type_id)) AS license_type_name',
                [$locale],
            );

        foreach (['clinic' => 'clinic_id', 'type' => 'license_type_id', 'status' => 'verification_status'] as $filter => $column) {
            if ($filters[$filter] !== '') {
                $query->where($column, $filters[$filter]);
            }
        }

        match ($filters['expiry']) {
            'expired' => $query->whereNotNull('expires_on')->where('expires_on', '<', $today),
            'expiring' => $query->whereNotNull('expires_on')->whereBetween('expires_on', [$today, $soon]),
            'valid' => $query->where(fn ($where) => $where->whereNull('expires_on')->orWhere('expires_on', '>=', $today)),
            default => null,
        };

        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("LOWER(license_number) LIKE ? ESCAPE '!'", [$term]);
        }

        // Licenses without an expiry date sort last when sorting by expiry, in either direction.
        if ($filters['sort'] === 'expires_on') {
            $query->orderByRaw('CASE WHEN expires_on IS NULL THEN 1 ELSE 0 END');
        }

        return $query->orderBy($filters['sort'], $filters['dir'])->orderBy('id')
            ->paginate($filters['per_page'])->appends($filters);
    }
}
