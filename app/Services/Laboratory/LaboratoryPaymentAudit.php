<?php

namespace App\Services\Laboratory;

use App\Models\Audit\AuditLog;
use App\Models\Laboratory\LaboratoryPayment;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class LaboratoryPaymentAudit
{
    public function __construct(private readonly AuditTrail $trail) {}

    /** @param array{int, int, string, string, string} $values */
    public function fingerprint(array $values): string
    {
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }

    /** @param array<string,mixed> $before */
    public function record(User $actor, LaboratoryPayment $payment, string $action, array $before = [], ?string $fingerprint = null, ?string $reason = null): void
    {
        $id = $this->trail->record('laboratory_payment.'.$action, 'laboratory_payment', $payment->id, $actor, clinicId: $payment->clinic_id);
        $changes = [];
        foreach ($payment->getAttributes() as $key => $value) {
            if ($key === 'idempotency_key' || ($before[$key] ?? null) === $value) {
                continue;
            }
            $changes[$key] = $key === 'payment_no' ? [null, 'assigned'] : [isset($before[$key]) ? (string) $before[$key] : null, $value === null ? null : (string) $value];
        }
        if ($fingerprint !== null) {
            $changes['request_fingerprint'] = [null, $fingerprint];
        }
        if ($reason !== null) {
            $changes['reason'] = [null, $reason];
        }
        $this->trail->recordChanges($id, $changes);
    }

    public function creator(LaboratoryPayment $payment, ?string $fingerprint = null): int
    {
        $log = AuditLog::where(['clinic_id' => $payment->clinic_id, 'entity_type' => 'laboratory_payment', 'entity_id' => (string) $payment->id,
            'action' => 'laboratory_payment.created', 'result' => 'success'])->first();
        if (! $log || ! $log->actor_id || ! $this->trail->verify($log)) {
            throw ValidationException::withMessages(['payment' => __('Payment creation could not be verified.')]);
        }
        if ($fingerprint !== null) {
            $change = DB::table('audit_log_changes')->where(['audit_log_id' => $log->id, 'field' => 'request_fingerprint'])->first();
            if (! $change || ! is_string($change->new_value) || ! $this->trail->verifyChange([
                'audit_log_id' => $change->audit_log_id,
                'field' => $change->field,
                'old_value' => $change->old_value,
                'new_value' => $change->new_value,
                'integrity_hash' => $change->integrity_hash,
            ]) || ! hash_equals($change->new_value, $fingerprint)) {
                throw ValidationException::withMessages(['idempotency_key' => __('This form was already used. Start a new payment.')]);
            }
        }

        return (int) $log->actor_id;
    }
}
