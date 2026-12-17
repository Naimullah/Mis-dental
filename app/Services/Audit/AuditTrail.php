<?php

namespace App\Services\Audit;

use App\Models\Audit\AuditLog;
use App\Models\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class AuditTrail
{
    public function record(
        string $action,
        string $entityType,
        int|string|null $entityId = null,
        ?User $actor = null,
        string $result = 'success',
        string $source = 'web',
        ?int $clinicId = null,
        ?string $scope = null,
    ): string {
        $scope = $actor?->scope === 'clinic' ? 'clinic' : ($scope ?? 'platform');
        if (! in_array($scope, ['platform', 'clinic'], true)
            || ! in_array($source, ['web', 'auth', 'console'], true)
            || ! in_array($result, ['success', 'failure'], true)
            || ! preg_match('/\A[a-z][a-z_.]{1,79}\z/', $action)
            || ! preg_match('/\A[a-z][a-z_]{1,39}\z/', $entityType)
            || ($entityId !== null && ! preg_match('/\A[a-z0-9_:.\-]{1,80}\z/i', (string) $entityId))) {
            throw new InvalidArgumentException('Invalid audit event fields.');
        }

        $record = [
            'id' => (string) Str::ulid(),
            'occurred_at' => now()->utc()->format('Y-m-d H:i:s'),
            'actor_id' => $actor?->id,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId === null ? null : (string) $entityId,
            'clinic_id' => $clinicId,
            'result' => $result,
            'source' => $source,
            'scope' => $scope,
        ];

        if (! DB::table('audit_logs')->insert([...$record, 'integrity_hash' => $this->sign($record)])) {
            throw new RuntimeException('Audit recording failed.');
        }

        return $record['id'];
    }

    /**
     * Before-and-after values of one recorded event, signed like the event.
     *
     * @param  array<string, array{0: string|null, 1: string|null}>  $changes  field => [old, new]
     */
    public function recordChanges(string $logId, array $changes): void
    {
        foreach ($changes as $field => [$old, $new]) {
            if ($old === $new) {
                continue;
            }
            $row = ['audit_log_id' => $logId, 'field' => (string) $field, 'old_value' => $old, 'new_value' => $new];
            if (! DB::table('audit_log_changes')->insert([...$row, 'integrity_hash' => $this->sign($row)])) {
                throw new RuntimeException('Audit recording failed.');
            }
        }
    }

    public function verify(AuditLog $log): bool
    {
        return hash_equals($log->getRawOriginal('integrity_hash'), $this->sign([
            'id' => $log->getRawOriginal('id'),
            'occurred_at' => $log->getRawOriginal('occurred_at'),
            'actor_id' => $log->getRawOriginal('actor_id') === null ? null : (int) $log->getRawOriginal('actor_id'),
            'action' => $log->getRawOriginal('action'),
            'entity_type' => $log->getRawOriginal('entity_type'),
            'entity_id' => $log->getRawOriginal('entity_id'),
            'clinic_id' => $log->getRawOriginal('clinic_id') === null ? null : (int) $log->getRawOriginal('clinic_id'),
            'result' => $log->getRawOriginal('result'),
            'source' => $log->getRawOriginal('source'),
            'scope' => $log->getRawOriginal('scope'),
        ]));
    }

    /**
     * @param  array{audit_log_id: string, field: string, old_value: string|null, new_value: string|null, integrity_hash: string}  $change
     */
    public function verifyChange(array $change): bool
    {
        return hash_equals($change['integrity_hash'], $this->sign([
            'audit_log_id' => $change['audit_log_id'],
            'field' => $change['field'],
            'old_value' => $change['old_value'],
            'new_value' => $change['new_value'],
        ]));
    }

    /** @param array<string, int|string|null> $record */
    private function sign(array $record): string
    {
        $key = config('audit.key') ?: config('app.key');
        if (! is_string($key) || $key === '') {
            throw new RuntimeException('An audit signing key is required.');
        }

        return hash_hmac('sha256', json_encode($record, JSON_THROW_ON_ERROR), $key);
    }
}
