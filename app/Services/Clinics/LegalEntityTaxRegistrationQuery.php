<?php

namespace App\Services\Clinics;

use App\Models\Clinics\Clinic;
use App\Models\LegalEntities\LegalEntityTaxRegistration;
use App\Models\Users\User;
use App\Policies\LegalEntityTaxRegistrationPolicy;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class LegalEntityTaxRegistrationQuery
{
    public function filters(Request $request): array
    {
        $q = $request->query('q');
        $status = $request->query('status');
        $sort = $request->query('sort');
        $size = filter_var($request->query('per_page'), FILTER_VALIDATE_INT);

        return [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'status' => in_array($status, ['effective', 'scheduled', 'expired'], true) ? $status : '',
            'sort' => in_array($sort, ['valid_from', 'valid_until', 'tax_type'], true) ? $sort : 'valid_from',
            'dir' => $request->query('dir') === 'asc' ? 'asc' : 'desc',
            'per_page' => in_array($size, [10, 25, 50], true) ? $size : 25,
        ];
    }

    public function paginate(User $actor, Clinic $clinic, array $filters): LengthAwarePaginator
    {
        app(LegalEntityTaxRegistrationPolicy::class)->authorize($actor, $clinic, 'view');
        $query = LegalEntityTaxRegistration::query()->where('clinic_id', $clinic->id)
            ->with(['legalEntity' => fn ($entity) => $entity->where('clinic_id', $clinic->id)
                ->select(['id', 'clinic_id', 'legal_name', 'registration_status'])]);

        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn (Builder $where) => $where
                ->whereRaw("tax_type LIKE ? ESCAPE '!'", [$term])
                ->orWhereHas('legalEntity', fn (Builder $entity) => $entity->where('clinic_id', $clinic->id)->whereRaw("LOWER(legal_name) LIKE ? ESCAPE '!'", [$term])));
        }

        match ($filters['status']) {
            'effective' => $query->whereRaw('valid_from <= CURRENT_DATE')
                ->where(fn (Builder $where) => $where->whereNull('valid_until')->orWhereRaw('valid_until >= CURRENT_DATE')),
            'scheduled' => $query->whereRaw('valid_from > CURRENT_DATE'),
            'expired' => $query->whereRaw('valid_until < CURRENT_DATE'),
            default => null,
        };

        return $query->orderBy($filters['sort'], $filters['dir'])->orderBy('id')
            ->paginate($filters['per_page'], ['id', 'clinic_id', 'legal_entity_id', 'tax_type', 'valid_from', 'valid_until'])
            ->appends($filters);
    }
}
