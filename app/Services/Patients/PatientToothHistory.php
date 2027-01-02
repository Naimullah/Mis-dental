<?php

namespace App\Services\Patients;

use App\Models\Branches\ClinicBranch;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PatientToothHistory
{
    /**
     * The caller has authorized and journalled this patient read.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function read(ClinicBranch $branch, int $patient, array $filters): array
    {
        $system = DB::table('clinic_settings')->where('clinic_id', $branch->clinic_id)->value('default_dental_numbering_code') ?: 'fdi';
        $teeth = DB::table('teeth as t')
            ->leftJoin('tooth_number_mappings as m', fn ($j) => $j->on('m.tooth_id', '=', 't.id')->where('m.numbering_system_code', $system))
            ->selectRaw('t.id, t.tooth_code, COALESCE(m.display_code, t.tooth_code) as number');

        $events = DB::table('patient_tooth_events as e')
            ->where(['e.clinic_id' => $branch->clinic_id, 'e.branch_id' => $branch->id, 'e.patient_id' => $patient])
            ->leftJoin('session_procedures as p', fn ($j) => $j->on('p.clinic_id', '=', 'e.clinic_id')->on('p.id', '=', 'e.procedure_id'))
            ->join('tooth_status_codes as c', 'c.code', '=', 'e.tooth_status_code');

        // Select the latest eligible observation before applying any history filters.
        // Inactive codes retain their history. An unreviewed code or renamed label cannot set current status.
        $labels = config('tooth-status-codes.reviewed_labels', []);
        $reviewed = DB::table('tooth_status_codes')->whereIn('code', array_keys($labels))
            ->pluck('english_name', 'code')->filter(fn ($name, $code) => $labels[$code] === $name)->keys();
        $ranked = (clone $events)->whereNotNull('e.tooth_id')->whereIn('c.code', $reviewed)
            ->where(fn (Builder $q) => $q->whereNotNull('e.examination_id')->orWhere('p.status', 'signed'))
            ->select(['e.tooth_id', 'e.id as event_id', 'e.tooth_status_code', 'e.occurred_at', 'c.english_name'])
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY e.tooth_id ORDER BY e.occurred_at DESC, e.id DESC) AS position');
        $chart = (clone $teeth)->leftJoinSub($ranked, 'r', fn ($j) => $j->on('r.tooth_id', '=', 't.id')->where('r.position', 1))
            ->addSelect(['r.event_id', 'r.tooth_status_code', 'r.english_name', 'r.occurred_at'])->orderBy('t.tooth_code')->get();

        $events->leftJoinSub($teeth, 'tooth', 'tooth.id', '=', 'e.tooth_id')
            ->select(['e.id', 'e.event_type', 'e.examination_id', 'e.procedure_id', 'e.occurred_at', 'e.tooth_status_code',
                'e.recorded_by', 'tooth.number', 'c.english_name', 'p.status as procedure_status']);
        $term = trim($filters['q'] ?? '');
        if ($term !== '') {
            $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $events->where(fn (Builder $query) => $query->whereRaw("tooth.number LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("e.tooth_status_code LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("c.english_name LIKE ? ESCAPE '!'", [$pattern]));
        }
        if (! empty($filters['source'])) {
            $events->where('e.event_type', $filters['source']);
        }
        if (! empty($filters['from'])) {
            $events->where('e.occurred_at', '>=', $filters['from'].' 00:00:00');
        }
        if (! empty($filters['to'])) {
            $events->where('e.occurred_at', '<=', $filters['to'].' 23:59:59');
        }
        $order = ($filters['sort'] ?? 'newest') === 'oldest' ? 'asc' : 'desc';
        $page = $events->orderBy('e.occurred_at', $order)->orderBy('e.id', $order)->paginate(10)->appends($filters);

        return ['chart' => $chart, 'numbering' => $system, 'events' => $page];
    }
}
