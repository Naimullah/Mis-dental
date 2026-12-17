<?php

namespace App\Services\Clinics;

use App\Enums\ClinicContactType;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\ClinicContact;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class ClinicContactQuery
{
    public function filters(Request $request): array
    {
        $q = $request->query('q');
        $type = $request->query('type');
        $visibility = $request->query('visibility');
        $sort = $request->query('sort');
        $size = filter_var($request->query('per_page'), FILTER_VALIDATE_INT);

        return [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 120) : '',
            'clinic' => filter_var($request->query('clinic'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: '',
            'type' => is_string($type) ? ClinicContactType::tryFrom($type)?->value ?? '' : '',
            'visibility' => in_array($visibility, ['public', 'private'], true) ? $visibility : '',
            'sort' => in_array($sort, ['contact_type', 'contact_value', 'created_at'], true) ? $sort : 'contact_type',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
            'per_page' => in_array($size, [10, 25, 50], true) ? $size : 25,
        ];
    }

    public function paginate(array $filters, ?ClinicBranch $branch = null): LengthAwarePaginator
    {
        $query = ($branch === null ? ClinicContact::query() : $branch->contacts()->getQuery()->where('clinic_id', $branch->clinic_id))
            ->with('clinic:id,name,status');
        if ($filters['clinic'] !== '') {
            $query->where('clinic_id', $filters['clinic']);
        }
        if ($filters['type'] !== '') {
            $query->where('contact_type', $filters['type']);
        }
        if ($filters['visibility'] !== '') {
            $query->where('is_public', $filters['visibility'] === 'public');
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function (Builder $where) use ($term, $branch): void {
                $where->whereRaw("LOWER(contact_value) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("LOWER(normalized_value) LIKE ? ESCAPE '!'", [$term]);
                if ($branch === null) {
                    $where->orWhereHas('clinic', fn (Builder $clinic) => $clinic->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$term]));
                }
            });
        }

        return $query->orderBy($filters['sort'], $filters['dir'])->orderBy('id')
            ->paginate($filters['per_page'], ['id', 'clinic_id', 'contact_type', 'contact_value', 'is_primary', 'is_public'])
            ->appends($filters);
    }
}
