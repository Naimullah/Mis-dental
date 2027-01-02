<?php

namespace App\Services\Finance;

use App\Enums\AccountingPeriodStatus;
use App\Models\Clinics\Clinic;
use App\Models\Finance\AccountingPeriod;
use App\Models\Users\User;
use App\Policies\AccountingPeriodPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class AccountingPeriods
{
    public function __construct(private readonly AccountingPeriodPolicy $policy, private readonly AuditTrail $audit) {}

    /** @return LengthAwarePaginator<int, AccountingPeriod> */
    public function listing(User $actor, Clinic $clinic, string $search = '', string $status = 'all'): LengthAwarePaginator
    {
        $this->policy->authorize($actor, $clinic, 'view');

        return AccountingPeriod::query()->where('clinic_id', $clinic->id)
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when($search !== '', fn (Builder $query) => $query->whereHas('legalEntity', fn (Builder $entity) => $entity->where('legal_name', 'like', '%'.$search.'%')))
            ->orderByDesc('starts_on')->orderByDesc('id')->paginate(25)->withQueryString();
    }

    /** @param array<string, mixed> $data */
    public function create(User $actor, Clinic $clinic, array $data): AccountingPeriod
    {
        $this->policy->authorize($actor, $clinic, 'create');
        $data = $this->normalize($data);
        try {
            return DB::transaction(function () use ($actor, $clinic, $data): AccountingPeriod {
                DB::table('clinics')->where('id', $clinic->id)->lockForUpdate()->first();
                $this->assertEntity($clinic, (int) $data['legal_entity_id']);
                $this->assertNoOverlap($clinic, (int) $data['legal_entity_id'], $data['starts_on'], $data['ends_on']);
                $period = new AccountingPeriod;
                $period->forceFill([...$data, 'clinic_id' => $clinic->id, 'status' => AccountingPeriodStatus::Open]);
                $this->persist($period);
                $this->record($actor, $period, 'created', ['legal_entity_id' => [null, (string) $period->legal_entity_id], 'starts_on' => [null, $period->starts_on->toDateString()], 'ends_on' => [null, $period->ends_on?->toDateString()], 'status' => [null, 'open']]);

                return $period;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['starts_on' => __('This accounting period conflicts with an existing period.')]);
        }
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, Clinic $clinic, int $id, array $data): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        $data = $this->normalize($data);
        DB::transaction(function () use ($actor, $clinic, $id, $data): void {
            $period = $this->scoped($clinic)->lockForUpdate()->findOrFail($id);
            if ($period->status !== AccountingPeriodStatus::Open) {
                $this->refuse($actor, $clinic, $id, 'update', 'Only open periods can be edited.');
            }
            $this->assertEntity($clinic, (int) $data['legal_entity_id']);
            $this->assertNoOverlap($clinic, (int) $data['legal_entity_id'], $data['starts_on'], $data['ends_on'], $id);
            $old = ['legal_entity_id' => (string) $period->legal_entity_id, 'starts_on' => $period->starts_on->toDateString(), 'ends_on' => $period->ends_on?->toDateString()];
            $period->forceFill($data);
            $this->persist($period);
            $this->record($actor, $period, 'updated', ['legal_entity_id' => [$old['legal_entity_id'], (string) $period->legal_entity_id], 'starts_on' => [$old['starts_on'], $period->starts_on->toDateString()], 'ends_on' => [$old['ends_on'], $period->ends_on?->toDateString()]]);
        });
    }

    public function startClosing(User $actor, Clinic $clinic, int $id): void
    {
        $this->changeState($actor, $clinic, $id, AccountingPeriodStatus::Open, AccountingPeriodStatus::Closing, 'closing_started', ['status' => ['open', 'closing']]);
    }

    public function close(User $actor, Clinic $clinic, int $id): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        DB::transaction(function () use ($actor, $clinic, $id): void {
            $period = $this->scoped($clinic)->lockForUpdate()->findOrFail($id);
            if ($period->status !== AccountingPeriodStatus::Closing) {
                $this->refuse($actor, $clinic, $id, 'close', 'Only a period in closing can be closed.');
            }
            $drafts = DB::table('journal_entries')->where(['clinic_id' => $clinic->id, 'legal_entity_id' => $period->legal_entity_id, 'status' => 'draft'])
                ->where('accounting_date', '>=', $period->starts_on->toDateString())
                ->when($period->ends_on, fn ($q) => $q->where('accounting_date', '<=', $period->ends_on->toDateString()))->count();
            $period->forceFill(['status' => AccountingPeriodStatus::Closed, 'closed_by' => $actor->id, 'closed_at' => now()->utc()]);
            $this->persist($period);
            $this->record($actor, $period, 'closed', ['draft_journals' => [null, (string) $drafts], 'status' => ['closing', 'closed'], 'closed_by' => [null, (string) $actor->id], 'closed_at' => [null, $period->closed_at->toISOString()]]);
        });
    }

    public function reopen(User $actor, Clinic $clinic, int $id): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        DB::transaction(function () use ($actor, $clinic, $id): void {
            $period = $this->scoped($clinic)->lockForUpdate()->findOrFail($id);
            if ($period->status !== AccountingPeriodStatus::Closed) {
                $this->refuse($actor, $clinic, $id, 'reopen', 'Only a closed period can be reopened.');
            }
            $closedBy = $period->getRawOriginal('closed_by');
            $closedAt = $period->getRawOriginal('closed_at');
            $period->forceFill(['status' => AccountingPeriodStatus::Open, 'closed_by' => null, 'closed_at' => null]);
            $this->persist($period);
            $this->record($actor, $period, 'reopened', ['status' => ['closed', 'open'], 'closed_by' => [$closedBy === null ? null : (string) $closedBy, null], 'closed_at' => [$closedAt === null ? null : (string) $closedAt, null]]);
        });
    }

    public function delete(User $actor, Clinic $clinic, int $id): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        DB::transaction(function () use ($actor, $clinic, $id): void {
            $period = $this->scoped($clinic)->lockForUpdate()->findOrFail($id);
            if ($period->status !== AccountingPeriodStatus::Open) {
                $this->refuse($actor, $clinic, $id, 'deleted', 'Only open periods can be archived.');
            }
            $period->delete();
            $this->record($actor, $period, 'archived', ['deleted_at' => [null, $period->deleted_at?->toISOString()]]);
        });
    }

    public function restore(User $actor, Clinic $clinic, int $id): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        DB::transaction(function () use ($actor, $clinic, $id): void {
            $period = AccountingPeriod::withTrashed()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
            if (! $period->trashed()) {
                throw ValidationException::withMessages(['period' => __('This accounting period is not archived.')]);
            }
            $this->assertEntity($clinic, (int) $period->legal_entity_id);
            $this->assertNoOverlap($clinic, (int) $period->legal_entity_id, $period->starts_on->toDateString(), $period->ends_on?->toDateString(), $id);
            $deletedAt = $period->getRawOriginal('deleted_at');
            $period->restore();
            $this->record($actor, $period, 'restored', ['deleted_at' => [$deletedAt, null]]);
        });
    }

    /** @param array<string, array{0: string|null, 1: string|null}> $changes */
    private function changeState(User $actor, Clinic $clinic, int $id, AccountingPeriodStatus $from, AccountingPeriodStatus $to, string $event, array $changes): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        DB::transaction(function () use ($actor, $clinic, $id, $from, $to, $event, $changes): void {
            $period = $this->scoped($clinic)->lockForUpdate()->findOrFail($id);
            if ($period->status !== $from) {
                $this->refuse($actor, $clinic, $id, $event, 'That accounting period state change is not allowed.');
            }
            $period->status = $to;
            $this->persist($period);
            $this->record($actor, $period, $event, $changes);
        });
    }

    /** @return Builder<AccountingPeriod> */
    private function scoped(Clinic $clinic): Builder
    {
        return AccountingPeriod::query()->where('clinic_id', $clinic->id);
    }

    private function assertEntity(Clinic $clinic, int $entityId): void
    {
        if (! DB::table('clinic_legal_entities')->where('clinic_id', $clinic->id)->where('id', $entityId)->exists()) {
            throw ValidationException::withMessages(['legal_entity_id' => __('Select a legal entity belonging to this clinic.')]);
        }
    }

    /** @param array<string, mixed> $data
     * @return array{legal_entity_id: int, starts_on: string, ends_on: string|null}
     */
    private function normalize(array $data): array
    {
        return [
            'legal_entity_id' => (int) $data['legal_entity_id'],
            'starts_on' => (string) $data['starts_on'],
            'ends_on' => isset($data['ends_on']) && $data['ends_on'] !== '' ? (string) $data['ends_on'] : null,
        ];
    }

    private function assertNoOverlap(Clinic $clinic, int $entityId, string $start, ?string $end, ?int $except = null): void
    {
        $query = $this->scoped($clinic)->where('legal_entity_id', $entityId)
            ->when($except, fn (Builder $builder) => $builder->where('id', '<>', $except))
            ->where('starts_on', '<=', $end ?? '9999-12-31')
            ->where(fn (Builder $builder) => $builder->whereNull('ends_on')->orWhere('ends_on', '>=', $start));
        if ($query->exists()) {
            throw ValidationException::withMessages(['starts_on' => __('Accounting periods for a legal entity cannot overlap.')]);
        }
    }

    private function persist(AccountingPeriod $period): void
    {
        if (! $period->save()) {
            throw new RuntimeException('The accounting period write was cancelled.');
        }
    }

    /** @param array<string, array{0: string|null, 1: string|null}> $changes */
    private function record(User $actor, AccountingPeriod $period, string $event, array $changes): void
    {
        $log = $this->audit->record('clinic.accounting_period_'.$event, 'accounting_period', $period->id, $actor, clinicId: $period->clinic_id);
        $this->audit->recordChanges($log, $changes);
    }

    private function refuse(User $actor, Clinic $clinic, int $id, string $event, string $message): never
    {
        $this->audit->record('clinic.accounting_period_'.$event.'_refused', 'accounting_period', $id, $actor, 'failure', clinicId: $clinic->id);
        throw ValidationException::withMessages(['period' => __($message)]);
    }
}
