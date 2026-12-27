<?php

namespace App\Services\Finance;

use App\Models\Clinics\Clinic;
use App\Models\Finance\ChartOfAccount;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Clinics\ClinicManagementAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ChartOfAccounts
{
    public function __construct(private readonly ClinicManagementAccess $access, private readonly AuditTrail $audit) {}

    public function listing(User $user, Clinic $clinic, string $search = '', bool $archived = false)
    {
        $this->access->authorize($user, $clinic, Permission::VIEW_CHART_OF_ACCOUNTS);

        return ChartOfAccount::query()->where('clinic_id', $clinic->id)->when($archived, fn ($q) => $q->onlyTrashed())
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('code', 'like', '%'.$search.'%')->orWhere('name', 'like', '%'.$search.'%')))
            ->orderBy('code')->paginate(25)->withQueryString();
    }

    public function save(User $user, Clinic $clinic, ?int $id, array $data): void
    {
        $this->access->authorize($user, $clinic, $id ? Permission::UPDATE_CHART_OF_ACCOUNTS : Permission::CREATE_CHART_OF_ACCOUNTS);
        DB::transaction(function () use ($user, $clinic, $id, $data): void {
            DB::table('clinics')->where('id', $clinic->id)->lockForUpdate()->first();
            $parent = $data['parent_id'] ?? null;
            if ($parent) {
                $node = ChartOfAccount::query()->where('clinic_id', $clinic->id)->findOrFail($parent);
                if ($id && (int) $parent === $id) {
                    throw ValidationException::withMessages(['parent_id' => __('An account cannot parent itself.')]);
                }
                while ($node) {
                    if ($id && (int) $node->id === $id) {
                        throw ValidationException::withMessages(['parent_id' => __('Account hierarchy cannot contain a cycle.')]);
                    }$node = $node->parent_id ? ChartOfAccount::query()->where('clinic_id', $clinic->id)->find($node->parent_id) : null;
                }
            }
            $query = ChartOfAccount::withTrashed()->where('clinic_id', $clinic->id);
            if ($id) {
                $row = $query->findOrFail($id);
                if ($row->code !== $data['code']) {
                    throw ValidationException::withMessages(['code' => __('Account codes cannot change.')]);
                }
                $this->assertHistoryKept($row, $data);
                $row->forceFill($data);
                $row->save();
            } else {
                $row = new ChartOfAccount;
                $row->forceFill([...$data, 'clinic_id' => $clinic->id]);
                $row->save();
            }
            $this->audit->record($id ? 'clinic.chart_account_updated' : 'clinic.chart_account_created', 'chart_of_account', $row->id, $user, clinicId: $clinic->id);
        });
    }

    /**
     * Changing the class or normal balance of an account with posted lines would reinterpret the ledger.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertHistoryKept(ChartOfAccount $row, array $data): void
    {
        if (! JournalLineRules::available()) {
            return;
        }
        $changed = array_filter(['account_class', 'normal_balance'], fn (string $field): bool => array_key_exists($field, $data)
            && $data[$field] !== $row->getRawOriginal($field));
        // Posted and reversed entries keep their posting time; a voided draft never had one.
        if ($changed !== [] && DB::table('journal_entry_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where(['l.clinic_id' => $row->getAttribute('clinic_id'), 'l.account_id' => $row->getKey()])->whereNotNull('e.posted_at')->exists()) {
            throw ValidationException::withMessages([reset($changed) => __('This account has posted lines, so its class and normal balance cannot change.')]);
        }
    }

    public function archive(User $user, Clinic $clinic, int $id): void
    {
        $this->access->authorize($user, $clinic, Permission::UPDATE_CHART_OF_ACCOUNTS);
        DB::transaction(function () use ($user, $clinic, $id): void {
            $row = ChartOfAccount::query()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
            if (ChartOfAccount::query()->where('clinic_id', $clinic->id)->where('parent_id', $id)->exists()) {
                throw ValidationException::withMessages(['account' => __('Move child accounts before archiving this account.')]);
            }
            $row->delete();
            $this->audit->record('clinic.chart_account_archived', 'chart_of_account', $id, $user, clinicId: $clinic->id);
        });
    }

    public function restore(User $user, Clinic $clinic, int $id): void
    {
        $this->access->authorize($user, $clinic, Permission::UPDATE_CHART_OF_ACCOUNTS);
        DB::transaction(function () use ($user, $clinic, $id): void {
            $row = ChartOfAccount::withTrashed()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
            if (ChartOfAccount::query()->where('clinic_id', $clinic->id)->where('code', $row->code)->exists()) {
                throw ValidationException::withMessages(['code' => __('Account code is already in use.')]);
            }
            $row->restore();
            $this->audit->record('clinic.chart_account_restored', 'chart_of_account', $id, $user, clinicId: $clinic->id);
        });
    }
}
