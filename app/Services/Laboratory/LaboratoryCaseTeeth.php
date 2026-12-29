<?php

namespace App\Services\Laboratory;

use App\Enums\LaboratoryCaseStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Laboratory\LaboratoryCase;
use App\Models\Laboratory\LaboratoryCaseTooth;
use App\Models\Users\User;
use App\Policies\LaboratoryCaseToothPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The teeth of a laboratory case. LaboratoryCases calls the writes inside its own transaction, with the patient and case
 * rows locked and the closed-patient rule applied. Teeth are instructions: they change only while the case is ordered.
 * Adding needs the create permission; removing, or putting back a removed tooth, needs update. Audit records ids only.
 */
final class LaboratoryCaseTeeth
{
    public function __construct(private readonly LaboratoryCaseToothPolicy $policy, private readonly AuditTrail $audit) {}

    /**
     * The current tooth ids of the given cases of one clinic.
     *
     * @param  list<int>  $caseIds
     * @return array<int, list<int>>
     */
    public function ids(int $clinicId, array $caseIds): array
    {
        $ids = [];
        foreach (LaboratoryCaseTooth::query()->current()->where('clinic_id', $clinicId)->whereIn('case_id', $caseIds)
            ->orderBy('tooth_id')->get(['case_id', 'tooth_id']) as $link) {
            $ids[$link->case_id][] = $link->tooth_id;
        }

        return $ids;
    }

    /**
     * The tooth catalog, labelled in the clinic's own numbering system (FDI unless its settings say otherwise).
     *
     * @return list<array{id: int, code: string, name: string, dentition: string}>
     */
    public function catalog(int $clinicId): array
    {
        $system = DB::table('clinic_settings')->where('clinic_id', $clinicId)->value('default_dental_numbering_code');

        return array_values(DB::table('teeth as t')
            ->leftJoin('tooth_number_mappings as m', fn ($join) => $join->on('m.tooth_id', '=', 't.id')
                ->where('m.numbering_system_code', is_string($system) && $system !== '' ? $system : 'fdi'))
            ->orderBy('t.tooth_code')
            ->get(['t.id', 't.tooth_name', 't.dentition_type', DB::raw('coalesce(m.display_code, t.tooth_code) as display_code')])
            ->map(fn (object $row): array => ['id' => (int) $row->id, 'code' => (string) $row->display_code,
                'name' => (string) $row->tooth_name, 'dentition' => (string) $row->dentition_type])->all());
    }

    /**
     * Replaces the case's teeth with the wanted set.
     *
     * @param  list<int|string>  $wanted
     */
    public function sync(User $actor, ClinicBranch $branch, LaboratoryCase $case, array $wanted): void
    {
        $this->policy->authorize($actor, $branch, 'view');
        $wanted = array_values(array_unique(array_map(intval(...), $wanted)));
        $links = LaboratoryCaseTooth::where(['clinic_id' => $case->clinic_id, 'case_id' => $case->id])->lockForUpdate()->get();
        $current = $links->whereNull('deleted_at')->pluck('tooth_id')->all();
        $removedBefore = $links->whereNotNull('deleted_at')->pluck('tooth_id')->all();

        $remove = array_values(array_diff($current, $wanted));
        $restore = array_values(array_intersect($wanted, $removedBefore));
        $add = array_values(array_diff($wanted, $current, $removedBefore));
        if ($remove === [] && $restore === [] && $add === []) {
            return;
        }
        if ($add !== []) {
            $this->policy->authorize($actor, $branch, 'create');
        }
        if ($remove !== [] || $restore !== []) {
            $this->policy->authorize($actor, $branch, 'update');
        }
        if ($case->status !== LaboratoryCaseStatus::Ordered) {
            throw ValidationException::withMessages(['status' => __('The teeth of a case can change only while it is ordered.')]);
        }
        if ($add !== [] && DB::table('teeth')->whereIn('id', $add)->count() !== count($add)) {
            throw ValidationException::withMessages(['tooth_ids' => __('Choose teeth from the tooth list.')]);
        }

        $link = fn (int $tooth) => DB::table('laboratory_case_teeth')->where(['clinic_id' => $case->clinic_id, 'case_id' => $case->id, 'tooth_id' => $tooth]);
        foreach ($remove as $tooth) {
            $link($tooth)->update(['deleted_at' => Carbon::now('UTC')->format('Y-m-d H:i:s')]);
            $this->record($actor, $case, 'removed', [(string) $tooth, null]);
        }
        foreach ($restore as $tooth) {
            $link($tooth)->update(['deleted_at' => null]);
            $this->record($actor, $case, 'restored', [null, (string) $tooth]);
        }
        foreach ($add as $tooth) {
            $this->insert($actor, $case, $tooth);
        }
    }

    /** A remake is a new order with the same instructions, so it takes the original's current teeth. */
    public function copy(User $actor, LaboratoryCase $original, LaboratoryCase $remake): void
    {
        foreach ($this->ids($original->clinic_id, [$original->id])[$original->id] ?? [] as $tooth) {
            $this->insert($actor, $remake, $tooth);
        }
    }

    private function insert(User $actor, LaboratoryCase $case, int $tooth): void
    {
        DB::table('laboratory_case_teeth')->insert(['case_id' => $case->id, 'tooth_id' => $tooth, 'clinic_id' => $case->clinic_id]);
        $this->record($actor, $case, 'added', [null, (string) $tooth]);
    }

    /** @param array{0: string|null, 1: string|null} $change */
    private function record(User $actor, LaboratoryCase $case, string $event, array $change): void
    {
        $log = $this->audit->record('clinic.laboratory_case_tooth_'.$event, 'laboratory_case_tooth', $case->id, $actor, clinicId: $case->clinic_id);
        $this->audit->recordChanges($log, ['tooth_id' => $change]);
    }
}
