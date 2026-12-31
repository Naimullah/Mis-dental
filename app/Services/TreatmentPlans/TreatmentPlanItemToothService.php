<?php

namespace App\Services\TreatmentPlans;

use App\Models\Branches\ClinicBranch;
use App\Models\TreatmentPlans\TreatmentPlanItem;
use App\Models\Users\User;
use App\Policies\TreatmentPlanItemPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sets and reads the teeth of a treatment plan item. Writes are called by the treatment plan item service inside its
 * transaction (plan, patient and item rows already locked, draft-plan and closed-patient rules already applied), and
 * the database freezes the links once the item or plan leaves draft. The whole set is replaced in one call: tooth view
 * is always needed, tooth create to add and tooth update to remove. Audit records the item and tooth ids only.
 */
final class TreatmentPlanItemToothService
{
    public function __construct(private readonly TreatmentPlanItemPolicy $policy, private readonly AuditTrail $audit) {}

    /** @return list<int> The tooth ids of an item, ascending. */
    public function ids(int $clinicId, int $itemId): array
    {
        $ids = DB::table('treatment_plan_item_teeth')->where(['clinic_id' => $clinicId, 'plan_item_id' => $itemId])->orderBy('tooth_id')->pluck('tooth_id')->all();

        return array_values(array_map(static fn ($id): int => (int) $id, $ids));
    }

    /** @param list<int> $wanted */
    public function sync(User $actor, ClinicBranch $branch, TreatmentPlanItem $item, array $wanted): void
    {
        $wanted = array_values(array_unique($wanted));
        $existing = $this->ids((int) $item->clinic_id, (int) $item->id);
        $add = array_values(array_diff($wanted, $existing));
        $remove = array_values(array_diff($existing, $wanted));
        $this->policy->authorizeTeeth($actor, $branch, $add !== [], $remove !== []);
        if ($add !== [] && DB::table('teeth')->whereIn('id', $add)->count() !== count($add)) {
            throw ValidationException::withMessages(['tooth_ids' => __('Choose teeth from the tooth list.')]);
        }

        foreach ($remove as $tooth) {
            DB::table('treatment_plan_item_teeth')->where(['clinic_id' => $item->clinic_id, 'plan_item_id' => $item->id, 'tooth_id' => $tooth])->delete();
            $this->record($actor, $item, 'removed', [(string) $tooth, null]);
        }
        foreach ($add as $tooth) {
            $this->add($actor, $item, $tooth);
        }
    }

    /** Plan-link rule: a new plan version carries the teeth of each copied item. Part of the plan action, so no tooth permission. */
    public function copy(User $actor, TreatmentPlanItem $from, TreatmentPlanItem $to): void
    {
        foreach ($this->ids((int) $from->clinic_id, (int) $from->id) as $tooth) {
            $this->add($actor, $to, $tooth);
        }
    }

    /** @return list<array<string, mixed>> The teeth of an item, labelled with the clinic's numbering system. */
    public function teethOf(int $clinicId, int $itemId): array
    {
        $rows = $this->labelled($clinicId)->join('treatment_plan_item_teeth as it', 'it.tooth_id', '=', 't.id')
            ->where(['it.clinic_id' => $clinicId, 'it.plan_item_id' => $itemId])->orderBy('t.tooth_code')
            ->get(['t.id as tooth_id', 't.tooth_code', 't.tooth_name', 't.dentition_type', DB::raw('coalesce(m.display_code, t.tooth_code) as display_code')]);

        return array_values($rows->map(fn ($r): array => (array) $r)->all());
    }

    /** @return list<array<string, mixed>> The whole tooth catalog, labelled with the clinic's numbering system. */
    public function catalog(int $clinicId): array
    {
        $rows = $this->labelled($clinicId)->orderBy('t.tooth_code')
            ->get(['t.id', 't.tooth_code', 't.tooth_name', 't.dentition_type', DB::raw('coalesce(m.display_code, t.tooth_code) as display_code')]);

        return array_values($rows->map(fn ($r): array => (array) $r)->all());
    }

    /**
     * @param  list<int>  $itemIds
     * @return array<int, string> Comma separated tooth labels per item id (items without teeth are absent).
     */
    public function codes(int $clinicId, array $itemIds): array
    {
        $rows = $this->labelled($clinicId)->join('treatment_plan_item_teeth as it', 'it.tooth_id', '=', 't.id')
            ->where('it.clinic_id', $clinicId)->whereIn('it.plan_item_id', $itemIds)->orderBy('t.tooth_code')
            ->get(['it.plan_item_id', DB::raw('coalesce(m.display_code, t.tooth_code) as display_code')]);

        return $rows->groupBy('plan_item_id')->map(fn ($teeth): string => $teeth->pluck('display_code')->implode(','))->all();
    }

    /** The shared catalog joined to the clinic's own numbering system (FDI unless its settings say otherwise). */
    private function labelled(int $clinicId): Builder
    {
        $code = DB::table('clinic_settings')->where('clinic_id', $clinicId)->value('default_dental_numbering_code');
        $system = is_string($code) && preg_match('/\A[a-z0-9_]{1,32}\z/', $code) === 1 ? $code : 'fdi';

        return DB::table('teeth as t')->leftJoin('tooth_number_mappings as m', fn ($j) => $j->on('m.tooth_id', '=', 't.id')->where('m.numbering_system_code', $system));
    }

    private function add(User $actor, TreatmentPlanItem $item, int $tooth): void
    {
        DB::table('treatment_plan_item_teeth')->insert(['plan_item_id' => $item->id, 'tooth_id' => $tooth, 'clinic_id' => $item->clinic_id,
            'created_by' => $actor->id, 'created_at' => Carbon::now('UTC')->format('Y-m-d H:i:s')]);
        $this->record($actor, $item, 'added', [null, (string) $tooth]);
    }

    /** @param array{0: string|null, 1: string|null} $change */
    private function record(User $actor, TreatmentPlanItem $item, string $event, array $change): void
    {
        $auditId = $this->audit->record('treatment_plan_item_tooth.'.$event, 'treatment_plan_item_tooth', $item->id, $actor, clinicId: (int) $item->clinic_id);
        $this->audit->recordChanges($auditId, ['tooth_id' => $change]);
    }
}
