<?php

namespace App\Services\Audit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/**
 * Audit events for the P01 master data. Call inside the same transaction as the write, so
 * that a change and its record are kept or discarded together.
 */
final class MasterDataAudit
{
    public function __construct(private readonly AuditTrail $trail) {}

    /**
     * Saves the model and records what happened; an unchanged model records nothing.
     *
     * @param  array<string, array{0: string|null, 1: string|null}>|null  $changes  field => [old, new], stored with the event
     */
    public function save(Model $model, string $entity, ?string $event = null, ?array $changes = null): void
    {
        $changed = array_keys($model->getDirty());
        $event ??= match (true) {
            ! $model->exists => 'created',
            $changed === ['is_active'] => $model->getAttribute('is_active') ? 'activated' : 'deactivated',
            $changed === ['status'] => $model->getAttribute('status') === 'active' ? 'activated' : 'deactivated',
            default => 'updated',
        };
        $write = ! $model->exists || $changed !== [];

        if (! $model->save()) {
            throw new RuntimeException("The {$entity} write was cancelled.");
        }

        if ($write) {
            $this->record($entity, $event, $model->getKey(), $changes);
        }
    }

    /** A refused write. Call outside any transaction, so the record is kept. */
    public function refused(string $entity, int|string $id): void
    {
        $user = Auth::user();

        $this->trail->record("{$entity}.write_refused", $entity, $id, $user, 'failure', $user === null ? 'console' : 'web');
    }

    /** @param array<string, array{0: string|null, 1: string|null}>|null $changes field => [old, new] */
    public function record(string $entity, string $event, int|string $id, ?array $changes = null): void
    {
        $user = Auth::user();

        $logId = $this->trail->record("{$entity}.{$event}", $entity, $id, $user, source: $user === null ? 'console' : 'web');
        if ($changes !== null) {
            $this->trail->recordChanges($logId, $changes);
        }
    }
}
