<?php

namespace App\Services\Clinics;

use App\Models\ClinicBranch;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class BranchLicenseQuery
{
    public function paginate(ClinicBranch $branch, array $filters, string $locale): LengthAwarePaginator
    {
        $query = $branch->licenses()->getQuery()->where('clinic_id', $branch->clinic_id)
            ->select(['id', 'license_type_id', 'license_number', 'issuing_authority', 'issued_on', 'expires_on', 'verification_status'])
            ->selectRaw('COALESCE((SELECT display_name FROM license_type_translations t WHERE t.license_type_id = branch_licenses.license_type_id AND t.locale_code = ?), (SELECT name FROM license_types WHERE id = branch_licenses.license_type_id)) AS license_type_name', [$locale]);

        foreach (['type' => 'license_type_id', 'status' => 'verification_status'] as $filter => $column) {
            if ($filters[$filter] !== '') {
                $query->where($column, $filters[$filter]);
            }
        }
        $today = today();
        match ($filters['expiry']) {
            'expired' => $query->where('expires_on', '<', $today->toDateString()),
            'expiring' => $query->whereBetween('expires_on', [$today->toDateString(), $today->addDays(ClinicLicenseQuery::EXPIRING_DAYS)->toDateString()]),
            'valid' => $query->where(fn ($where) => $where->whereNull('expires_on')->orWhere('expires_on', '>=', $today->toDateString())),
            default => null,
        };
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($where) => $where
                ->whereRaw("LOWER(license_number) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(issuing_authority) LIKE ? ESCAPE '!'", [$term]));
        }
        if ($filters['sort'] === 'expires_on') {
            $query->orderByRaw('CASE WHEN expires_on IS NULL THEN 1 ELSE 0 END');
        }

        return $query->orderBy($filters['sort'], $filters['dir'])->orderBy('id')
            ->paginate($filters['per_page'])->appends($filters);
    }
}
