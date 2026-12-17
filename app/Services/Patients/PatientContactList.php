<?php

namespace App\Services\Patients;

use App\Enums\PatientContactType;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\PatientContact;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;

/**
 * The contacts panel of one patient profile: search, filters, sorting and pagination.
 * One patient has few contacts, so search runs in PHP over the already-authorised rows: that gives
 * full Unicode case folding (Dari, Pashto), which the database does not, and treats % and _ literally.
 */
final class PatientContactList
{
    private const PER_PAGE = 10;

    public function __construct(private readonly PatientContactService $contacts) {}

    /** @return array<string, mixed> Props for the profile page; the caller has already checked visibility. */
    public function page(Request $request, ClinicBranch $branch, int $patientId): array
    {
        $filters = $request->validate([
            'pc_q' => ['nullable', 'string', 'max:180'],
            'pc_type' => ['nullable', Rule::enum(PatientContactType::class)],
            'pc_emergency' => ['nullable', 'boolean'],
            'pc_removed' => ['nullable', 'boolean'],
            'pc_sort' => ['nullable', Rule::in(['contact_name', 'created_at'])],
            'pc_direction' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);

        $query = $this->contacts->visible($request->user(), $branch, $patientId);
        if ($request->boolean('pc_removed')) {
            $query->onlyTrashed();
        }
        if (isset($filters['pc_type'])) {
            $query->where('contact_type', $filters['pc_type']);
        }
        if ($request->boolean('pc_emergency')) {
            $query->where('is_emergency', true);
        }

        $rows = $query->get();
        $term = PatientContactValue::nameKey(PatientContactValue::name((string) ($filters['pc_q'] ?? '')) ?? '');
        $phone = PatientContactValue::phoneTerm((string) ($filters['pc_q'] ?? ''));
        if ($term !== '') {
            $rows = $rows->filter(fn (PatientContact $contact): bool => str_contains(PatientContactValue::nameKey((string) $contact->contact_name), $term)
                || str_contains((string) $contact->email, $term)
                || ($phone !== '' && str_contains((string) $contact->phone_e164, $phone)));
        }

        $descending = ($filters['pc_direction'] ?? 'asc') === 'desc';
        $byDate = ($filters['pc_sort'] ?? 'contact_name') === 'created_at';
        // The primary contact leads whatever the order; ties fall back to the id for a stable page.
        $rows = $rows->sort(function (PatientContact $a, PatientContact $b) use ($byDate, $descending): int {
            if ($a->is_primary !== $b->is_primary) {
                return $a->is_primary ? -1 : 1;
            }
            $order = $byDate
                ? $a->created_at <=> $b->created_at
                : strcmp(PatientContactValue::nameKey((string) $a->contact_name), PatientContactValue::nameKey((string) $b->contact_name));
            if ($order !== 0) {
                return $descending ? -$order : $order;
            }

            return $a->getKey() <=> $b->getKey();
        })->values();

        $number = max(1, (int) $request->query('pc_page', 1));
        $paginator = new LengthAwarePaginator(
            $rows->forPage($number, self::PER_PAGE)->values(),
            $rows->count(),
            self::PER_PAGE,
            $number,
            ['path' => $request->url(), 'pageName' => 'pc_page'],
        );

        return [
            'patientContactFilters' => $filters,
            'patientContacts' => $paginator->appends($filters)->through(fn (PatientContact $contact): array => [
                'id' => $contact->getKey(),
                'contact_name' => $contact->contact_name,
                'relationship' => $contact->relationship?->value,
                'contact_type' => $contact->contact_type?->value,
                'phone' => $contact->phone_e164,
                'email' => $contact->email,
                'is_emergency' => $contact->is_emergency,
                'is_primary' => $contact->is_primary,
                'removed' => $contact->deleted_at !== null,
            ]),
        ];
    }
}
