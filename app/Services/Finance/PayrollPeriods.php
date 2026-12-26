<?php

namespace App\Services\Finance;

use App\Enums\PayrollPeriodStatus;
use App\Models\Clinics\Clinic;
use App\Models\Finance\PayrollPeriod;
use App\Models\Users\User;
use App\Policies\PayrollPeriodPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Writes for payroll periods. A period with payrolls never returns to open (so it is never
 * archived), and it cannot close while a payroll is a draft or approved.
 */
final class PayrollPeriods
{
    private const FIELDS = ['legal_entity_id', 'start_date', 'end_date', 'payment_due_on'];

    public function __construct(private readonly PayrollPeriodPolicy $policy, private readonly AuditTrail $audit) {}

    /** @param array<string, mixed> $data */
    public function create(User $actor, Clinic $clinic, array $data): PayrollPeriod
    {
        $this->policy->authorize($actor, $clinic, 'create');
        $data = $this->normalize($data);

        return DB::transaction(function () use ($actor, $clinic, $data): PayrollPeriod {
            $this->lock($clinic);
            $this->assertEntity($clinic, $data['legal_entity_id']);
            $this->assertNoOverlap($clinic, $data['legal_entity_id'], $data['start_date'], $data['end_date']);
            $period = new PayrollPeriod;
            $period->forceFill([...$data, 'clinic_id' => $clinic->id, 'status' => PayrollPeriodStatus::Open]);
            $this->persist($period);
            $changes = ['status' => [null, 'open']];
            foreach (self::FIELDS as $field) {
                $changes[$field] = [null, (string) $data[$field]];
            }
            $this->record($actor, $period, 'created', $changes);

            return $period;
        });
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, Clinic $clinic, int $id, array $data): void
    {
        $data = $this->normalize($data);
        $this->write($actor, $clinic, $id, 'update', function (PayrollPeriod $period) use ($actor, $clinic, $data): ?string {
            if ($period->status !== PayrollPeriodStatus::Open) {
                return 'Only open payroll periods can be edited.';
            }
            $this->assertEntity($clinic, $data['legal_entity_id']);
            $this->assertNoOverlap($clinic, $data['legal_entity_id'], $data['start_date'], $data['end_date'], $period->id);
            $changes = [];
            foreach (self::FIELDS as $field) {
                $changes[$field] = [(string) $period->getAttribute($field), (string) $data[$field]];
            }
            $period->forceFill($data);
            $this->persist($period);
            $this->record($actor, $period, 'updated', $changes);

            return null;
        });
    }

    public function startProcessing(User $actor, Clinic $clinic, int $id): void
    {
        $this->move($actor, $clinic, $id, PayrollPeriodStatus::Open, PayrollPeriodStatus::Processing, 'processing_started');
    }

    public function returnToOpen(User $actor, Clinic $clinic, int $id): void
    {
        $this->move($actor, $clinic, $id, PayrollPeriodStatus::Processing, PayrollPeriodStatus::Open, 'returned_to_open');
    }

    public function close(User $actor, Clinic $clinic, int $id): void
    {
        $this->move($actor, $clinic, $id, PayrollPeriodStatus::Processing, PayrollPeriodStatus::Closed, 'closed');
    }

    public function delete(User $actor, Clinic $clinic, int $id): void
    {
        $this->write($actor, $clinic, $id, 'archive', function (PayrollPeriod $period) use ($actor): ?string {
            if ($period->status !== PayrollPeriodStatus::Open) {
                return 'Only open payroll periods can be archived.';
            }
            if (! $period->delete()) {
                throw new RuntimeException('The payroll period write was cancelled.');
            }
            $this->record($actor, $period, 'archived', ['deleted_at' => [null, $period->deleted_at?->toISOString()]]);

            return null;
        });
    }

    public function restore(User $actor, Clinic $clinic, int $id): void
    {
        $this->write($actor, $clinic, $id, 'restore', function (PayrollPeriod $period) use ($actor, $clinic): ?string {
            if (! $period->trashed()) {
                return 'This payroll period is not archived.';
            }
            $this->assertEntity($clinic, $period->legal_entity_id);
            $this->assertNoOverlap($clinic, $period->legal_entity_id, $period->start_date, $period->end_date, $period->id);
            $deletedAt = $period->getRawOriginal('deleted_at');
            if (! $period->restore()) {
                throw new RuntimeException('The payroll period write was cancelled.');
            }
            $this->record($actor, $period, 'restored', ['deleted_at' => [$deletedAt, null]]);

            return null;
        }, withArchived: true);
    }

    private function move(User $actor, Clinic $clinic, int $id, PayrollPeriodStatus $from, PayrollPeriodStatus $to, string $event): void
    {
        $this->write($actor, $clinic, $id, $event, function (PayrollPeriod $period) use ($actor, $from, $to, $event): ?string {
            if ($period->status !== $from) {
                return 'That payroll period state change is not allowed.';
            }
            if ($to === PayrollPeriodStatus::Open && $this->hasPayrolls($period)) {
                return 'A period with payrolls cannot return to open.';
            }
            if ($to === PayrollPeriodStatus::Closed && $this->hasPayrolls($period, ['draft', 'approved'])) {
                return 'Pay or reverse every payroll before closing the period.';
            }
            $period->status = $to;
            $this->persist($period);
            $this->record($actor, $period, $event, ['status' => [$from->value, $to->value]]);

            return null;
        });
    }

    /**
     * Runs one locked change to an existing row. The callback returns a message to refuse it;
     * the refusal is audited after the transaction so that the record is kept.
     *
     * @param  callable(PayrollPeriod): (string|null)  $change
     */
    private function write(User $actor, Clinic $clinic, int $id, string $event, callable $change, bool $withArchived = false): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        $refusal = DB::transaction(function () use ($clinic, $id, $change, $withArchived): ?string {
            $this->lock($clinic);
            $query = PayrollPeriod::query()->where('clinic_id', $clinic->id);
            if ($withArchived) {
                $query->withTrashed();
            }

            return $change($query->lockForUpdate()->findOrFail($id));
        });
        if ($refusal !== null) {
            $this->audit->record('clinic.payroll_period_'.$event.'_refused', 'payroll_period', $id, $actor, 'failure', clinicId: $clinic->id);
            throw ValidationException::withMessages(['period' => __($refusal)]);
        }
    }

    /** @param list<string> $statuses any status when empty */
    private function hasPayrolls(PayrollPeriod $period, array $statuses = []): bool
    {
        // Table 133 may not be migrated yet on an existing database.
        return Schema::hasTable('payrolls') && DB::table('payrolls')->where('clinic_id', $period->clinic_id)->where('period_id', $period->id)
            ->when($statuses !== [], fn ($query) => $query->whereIn('status', $statuses))->exists();
    }

    private function lock(Clinic $clinic): void
    {
        DB::table('clinics')->where('id', $clinic->id)->lockForUpdate()->first();
    }

    private function assertEntity(Clinic $clinic, int $entityId): void
    {
        if (! DB::table('clinic_legal_entities')->where('clinic_id', $clinic->id)->where('id', $entityId)->where('registration_status', 'registered')->exists()) {
            throw ValidationException::withMessages(['legal_entity_id' => __('Select a registered legal entity of this clinic.')]);
        }
    }

    private function assertNoOverlap(Clinic $clinic, int $entityId, string $start, string $end, ?int $except = null): void
    {
        $overlaps = PayrollPeriod::query()->where('clinic_id', $clinic->id)->where('legal_entity_id', $entityId)
            ->when($except !== null, fn (Builder $query) => $query->where('id', '<>', $except))
            ->where('start_date', '<=', $end)->where('end_date', '>=', $start)->exists();
        if ($overlaps) {
            throw ValidationException::withMessages(['start_date' => __('Payroll periods for a legal entity cannot overlap.')]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{legal_entity_id: int, start_date: string, end_date: string, payment_due_on: string}
     */
    private function normalize(array $data): array
    {
        return [
            'legal_entity_id' => (int) $data['legal_entity_id'],
            'start_date' => (string) $data['start_date'],
            'end_date' => (string) $data['end_date'],
            'payment_due_on' => (string) $data['payment_due_on'],
        ];
    }

    private function persist(PayrollPeriod $period): void
    {
        if (! $period->save()) {
            throw new RuntimeException('The payroll period write was cancelled.');
        }
    }

    /** @param array<string, array{0: string|null, 1: string|null}> $changes */
    private function record(User $actor, PayrollPeriod $period, string $event, array $changes): void
    {
        $log = $this->audit->record('clinic.payroll_period_'.$event, 'payroll_period', $period->id, $actor, clinicId: $period->clinic_id);
        $this->audit->recordChanges($log, $changes);
    }
}
