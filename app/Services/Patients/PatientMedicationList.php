<?php

namespace App\Services\Patients;

use App\Enums\PatientMedicationStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\PatientMedication;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;

/**
 * The medications workflow page of one patient: search, status filter, sorting and pagination.
 * One patient has few medications, so search runs in PHP over the already-authorised rows, which gives
 * Unicode case folding (Dari, Pashto) and treats % and _ literally.
 */
final class PatientMedicationList
{
    private const PER_PAGE = 10;

    private const STATUS_ORDER = ['active' => 0, 'stopped' => 1, 'entered_in_error' => 2];

    public function __construct(private readonly PatientMedicationService $medications) {}

    /** @return array<string, mixed> */
    public function page(Request $request, ClinicBranch $branch, int $patientId): array
    {
        $filters = $request->validate([
            'pm_q' => ['nullable', 'string', 'max:180'],
            'pm_status' => ['nullable', Rule::enum(PatientMedicationStatus::class)],
            'pm_sort' => ['nullable', Rule::in(['status', 'medication_name', 'started_on', 'ended_on'])],
            'pm_direction' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);

        $query = $this->medications->visible($request->user(), $branch, $patientId);
        if (isset($filters['pm_status'])) {
            $query->where('status', $filters['pm_status']);
        }

        $rows = $query->get();
        $term = mb_strtolower(trim((string) ($filters['pm_q'] ?? '')), 'UTF-8');
        if ($term !== '') {
            $rows = $rows->filter(fn (PatientMedication $row): bool => str_contains(mb_strtolower((string) $row->medication_name, 'UTF-8'), $term)
                || str_contains(mb_strtolower((string) $row->dose_text, 'UTF-8'), $term)
                || str_contains(mb_strtolower((string) $row->frequency_text, 'UTF-8'), $term));
        }

        $descending = ($filters['pm_direction'] ?? 'asc') === 'desc';
        $sort = $filters['pm_sort'] ?? 'status';
        $key = fn (PatientMedication $row): int|string => match ($sort) {
            'medication_name' => mb_strtolower((string) $row->medication_name, 'UTF-8'),
            'started_on' => $row->started_on?->format('Y-m-d') ?? '',
            'ended_on' => $row->ended_on?->format('Y-m-d') ?? '',
            default => self::STATUS_ORDER[$row->status->value ?? 'entered_in_error'],
        };
        $rows = $rows->sort(function (PatientMedication $a, PatientMedication $b) use ($key, $descending): int {
            $order = $key($a) <=> $key($b);
            if ($order !== 0) {
                return $descending ? -$order : $order;
            }

            return strcmp(mb_strtolower((string) $a->medication_name, 'UTF-8'), mb_strtolower((string) $b->medication_name, 'UTF-8'))
                ?: $a->getKey() <=> $b->getKey();
        })->values();

        $number = max(1, (int) $request->query('pm_page', 1));
        $paginator = new LengthAwarePaginator(
            $rows->forPage($number, self::PER_PAGE)->values(),
            $rows->count(),
            self::PER_PAGE,
            $number,
            ['path' => $request->url(), 'pageName' => 'pm_page'],
        );

        return [
            'filters' => $filters,
            'medications' => $paginator->appends($filters)->through(fn (PatientMedication $row): array => [
                'id' => $row->getKey(),
                'medication_name' => $row->medication_name,
                'dose_text' => $row->dose_text,
                'frequency_text' => $row->frequency_text,
                'started_on' => $row->started_on?->format('Y-m-d'),
                'ended_on' => $row->ended_on?->format('Y-m-d'),
                'status' => $row->status?->value,
            ]),
        ];
    }
}
