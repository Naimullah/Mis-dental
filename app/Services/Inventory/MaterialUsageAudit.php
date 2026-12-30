<?php

namespace App\Services\Inventory;

use App\Models\Audit\AuditLog;
use App\Models\Inventory\TreatmentMaterialUsage;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;

final class MaterialUsageAudit
{
    private const ENTITY = 'treatment_material_usage';

    public function __construct(private readonly AuditTrail $audit) {}

    /** @param array<string,mixed> $before */
    public function record(TreatmentMaterialUsage $row, ?User $actor, string $currency, int $places, string $unit, array $before = []): void
    {
        $action = $before === [] ? 'created' : 'updated';
        $id = $this->audit->record(self::ENTITY.'.'.$action, self::ENTITY, $row->id, $actor,
            source: $actor ? 'web' : 'console', clinicId: $row->clinic_id, scope: 'clinic');
        $after = $row->getAttributes() + ['base_unit_code' => $unit];
        if ($before === []) {
            $after += ['currency_code' => $currency, 'minor_units' => $places];
        }
        $changes = [];
        foreach ($after as $field => $value) {
            $changes[$field] = [isset($before[$field]) ? (string) $before[$field] : null, $value === null ? null : (string) $value];
        }
        $this->audit->recordChanges($id, $changes);
    }

    /**
     * Only use verified creation evidence. Never reinterpret an old amount using today's branch currency.
     *
     * @param  list<int>  $ids  Already scoped to a visible session.
     * @return array<int,array{currency:string,places:int<0,max>}>
     */
    public function currencies(int $clinic, array $ids): array
    {
        $logs = AuditLog::where('clinic_id', $clinic)->where('entity_type', self::ENTITY)
            ->where('action', self::ENTITY.'.created')->whereIn('entity_id', array_map('strval', $ids))->get();
        $changes = DB::table('audit_log_changes')->whereIn('audit_log_id', $logs->pluck('id'))
            ->whereIn('field', ['currency_code', 'minor_units'])->get()->groupBy('audit_log_id');
        $results = [];
        foreach ($logs as $log) {
            if (! $this->audit->verify($log)) {
                continue;
            }
            $values = [];
            foreach ($changes->get($log->id, []) as $change) {
                if ($this->audit->verifyChange([
                    'audit_log_id' => $change->audit_log_id, 'field' => $change->field,
                    'old_value' => $change->old_value, 'new_value' => $change->new_value,
                    'integrity_hash' => $change->integrity_hash,
                ])) {
                    $values[$change->field] = $change->new_value;
                }
            }
            if (isset($values['currency_code'], $values['minor_units'])) {
                $results[(int) $log->entity_id] = ['currency' => $values['currency_code'], 'places' => max(0, (int) $values['minor_units'])];
            }
        }

        return $results;
    }
}
