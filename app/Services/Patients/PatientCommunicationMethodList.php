<?php

namespace App\Services\Patients;

use App\Enums\PatientCommunicationType;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\PatientCommunicationMethod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The contact-method panel of one patient profile: search, filters, sorting and pagination. */
final class PatientCommunicationMethodList
{
    private const COLUMNS = ['id', 'method_type', 'value', 'is_primary', 'verified_at', 'deleted_at'];

    public function __construct(private readonly PatientCommunicationMethodService $methods) {}

    /** @return array<string, mixed> Props for the profile page; the caller has already checked visibility. */
    public function page(Request $request, ClinicBranch $branch, int $patientId): array
    {
        $filters = $request->validate([
            'contact_q' => ['nullable', 'string', 'max:180'],
            'contact_type' => ['nullable', Rule::enum(PatientCommunicationType::class)],
            'contact_removed' => ['nullable', 'boolean'],
            'contact_sort' => ['nullable', Rule::in(['method_type', 'created_at'])],
            'contact_direction' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);

        $query = $this->methods->visible($request->user(), $branch, $patientId);
        if ($request->boolean('contact_removed')) {
            $query->onlyTrashed();
        }
        if (isset($filters['contact_type'])) {
            $query->where('method_type', $filters['contact_type']);
        }
        $search = PatientCommunicationValue::searchTerm((string) ($filters['contact_q'] ?? ''));
        if ($search !== '') {
            $term = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn (Builder $where) => $where->whereRaw("normalized_value LIKE ? ESCAPE '!'", [$term]));
        }

        return [
            'contactFilters' => $filters,
            'contactMethods' => $query
                ->orderBy($filters['contact_sort'] ?? 'method_type', $filters['contact_direction'] ?? 'asc')
                ->orderByDesc('is_primary')->orderBy('id')
                ->paginate(10, self::COLUMNS, 'contacts_page')->appends($filters)
                ->through(fn (PatientCommunicationMethod $method): array => [
                    'id' => $method->getKey(),
                    'method_type' => $method->method_type?->value,
                    'value' => $method->value,
                    'is_primary' => $method->is_primary,
                    'verified' => $method->verified_at !== null,
                    'removed' => $method->deleted_at !== null,
                ]),
        ];
    }
}
