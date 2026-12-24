<?php

namespace App\Services\Patients;

use App\Enums\PatientAllergySeverity;
use App\Enums\PatientAllergyStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\PatientAllergy;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The allergies panel of one patient profile: search, status filter, sorting and pagination.
 * One patient has few allergies, so search runs in PHP over the already-authorised rows, which gives
 * Unicode case folding (Dari, Pashto) and treats % and _ literally. The caller has checked the view permission.
 */
final class PatientAllergyList
{
    private const PER_PAGE = 10;

    private const SEVERITY_ORDER = ['severe' => 0, 'moderate' => 1, 'mild' => 2, 'unknown' => 3];

    private const STATUS_ORDER = ['active' => 0, 'inactive' => 1, 'entered_in_error' => 2];

    public function __construct(private readonly PatientAllergyService $allergies) {}

    /** @return array<string, mixed> */
    public function page(Request $request, ClinicBranch $branch, int $patientId): array
    {
        $filters = $request->validate([
            'pa_q' => ['nullable', 'string', 'max:180'],
            'pa_status' => ['nullable', Rule::enum(PatientAllergyStatus::class)],
            'pa_severity' => ['nullable', Rule::enum(PatientAllergySeverity::class)],
            'pa_sort' => ['nullable', Rule::in(['status', 'substance_name', 'severity', 'reviewed_at', 'created_at'])],
            'pa_direction' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);

        $query = $this->allergies->visible($request->user(), $branch, $patientId);
        if (isset($filters['pa_status'])) {
            $query->where('status', $filters['pa_status']);
        }
        if (isset($filters['pa_severity'])) {
            $query->where('severity', $filters['pa_severity']);
        }

        $rows = $query->get();
        $term = mb_strtolower(trim((string) ($filters['pa_q'] ?? '')), 'UTF-8');
        if ($term !== '') {
            $rows = $rows->filter(fn (PatientAllergy $row): bool => str_contains(mb_strtolower((string) $row->substance_name, 'UTF-8'), $term)
                || str_contains(mb_strtolower((string) $row->reaction, 'UTF-8'), $term));
        }

        $descending = ($filters['pa_direction'] ?? 'asc') === 'desc';
        $sort = $filters['pa_sort'] ?? 'status';
        $key = fn (PatientAllergy $row): int|string => match ($sort) {
            'substance_name' => mb_strtolower((string) $row->substance_name, 'UTF-8'),
            'severity' => self::SEVERITY_ORDER[$row->severity->value],
            'reviewed_at' => $row->reviewed_at?->format('Y-m-d H:i:s') ?? '',
            'created_at' => $row->created_at->format('Y-m-d H:i:s'),
            default => self::STATUS_ORDER[$row->status->value],
        };
        $rows = $rows->sort(function (PatientAllergy $a, PatientAllergy $b) use ($key, $descending): int {
            $order = $key($a) <=> $key($b);
            if ($order !== 0) {
                return $descending ? -$order : $order;
            }

            return strcmp(mb_strtolower((string) $a->substance_name, 'UTF-8'), mb_strtolower((string) $b->substance_name, 'UTF-8'))
                ?: $a->getKey() <=> $b->getKey();
        })->values();

        $number = max(1, (int) $request->query('pa_page', 1));
        $paginator = new LengthAwarePaginator(
            $rows->forPage($number, self::PER_PAGE)->values(),
            $rows->count(),
            self::PER_PAGE,
            $number,
            ['path' => $request->url(), 'pageName' => 'pa_page'],
        );

        $latest = DB::table('patient_allergy_events')->where('clinic_id', $branch->clinic_id)->where('patient_id', $patientId)
            ->whereIn('allergy_id', $paginator->getCollection()->pluck('id'))->groupBy('allergy_id')->selectRaw('MAX(id) as last_event');
        $actions = DB::table('patient_allergy_events')->where('clinic_id', $branch->clinic_id)->where('patient_id', $patientId)
            ->whereIn('id', $latest)->pluck('action', 'allergy_id');

        return [
            'patientAllergyFilters' => $filters,
            'patientAllergies' => $paginator->appends($filters)->through(fn (PatientAllergy $row): array => [
                'id' => $row->getKey(),
                'substance_name' => $row->substance_name,
                'reaction' => $row->reaction,
                'severity' => $row->severity?->value,
                'status' => $row->status?->value,
                'reviewed_at' => $row->reviewed_at?->format('Y-m-d'),
                'needs_review' => $row->reviewed_at !== null && ($actions[$row->id] ?? null) !== 'reviewed',
            ]),
        ];
    }
}
