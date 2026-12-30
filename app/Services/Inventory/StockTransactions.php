<?php

namespace App\Services\Inventory;

use App\Enums\StockTransactionType;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\StockTransaction;
use App\Models\Users\User;
use App\Policies\StockTransactionPolicy;
use App\Services\Audit\AuditTrail;
use App\Support\SafeText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class StockTransactions
{
    public function __construct(private readonly StockTransactionPolicy $policy, private readonly AuditTrail $audit) {}

    /** @return array{Builder<StockTransaction>,array<string,bool>} */
    public function listing(User $actor, Clinic $clinic, ClinicBranch $branch): array
    {
        $abilities = $this->policy->abilities($actor, $clinic, $branch);
        abort_unless($abilities['view'], 403);

        return [$this->adjustments($clinic, $branch), $abilities];
    }

    /** @return Builder<StockTransaction> */
    private function adjustments(Clinic $clinic, ClinicBranch $branch): Builder
    {
        // Only manual adjustments are available. Source rows need their own visibility checks before integration.
        return StockTransaction::where('clinic_id', $clinic->id)->where('branch_id', $branch->id)
            ->where('transaction_type', StockTransactionType::Adjustment);
    }

    public function save(User $actor, Clinic $clinic, ClinicBranch $branch, string $number, ?int $id = null): void
    {
        DB::transaction(function () use ($actor, $clinic, $branch, $number, $id): void {
            $clinic = Clinic::query()->sharedLock()->findOrFail($clinic->id);
            $branch = ClinicBranch::where('clinic_id', $clinic->id)->sharedLock()->findOrFail($branch->id);
            $this->requireAbility($actor, $clinic, $branch, $id === null ? 'create' : 'update');
            $number = mb_strtoupper(SafeText::normalize($number));
            if ($number === '' || mb_strlen($number) > 40 || SafeText::problem($number) !== null) {
                throw ValidationException::withMessages(['transaction_no' => __('Enter a transaction number of up to 40 characters.')]);
            }
            if ($id === null) {
                $row = new StockTransaction;
                $row->clinic_id = $clinic->id;
                $row->branch_id = $branch->id;
            } else {
                $row = $this->adjustments($clinic, $branch)->lockForUpdate()->findOrFail($id);
                if ($row->posted_at !== null) {
                    throw ValidationException::withMessages(['status' => __('Only draft adjustments can be edited.')]);
                }
            }

            $row->transaction_no = $number;
            if (! $row->isDirty()) {
                return;
            }
            $changes = [];
            $fields = $id === null ? $row->getAttributes() : $row->getDirty();
            foreach ($fields as $field => $value) {
                $original = $id === null ? null : $row->getRawOriginal($field);
                $changes[$field] = [$original === null ? null : (string) $original, (string) $value];
            }
            try {
                if (! $row->save()) {
                    throw new RuntimeException('Could not save stock transaction.');
                }
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['transaction_no' => __('This transaction number is already in use in this clinic.')]);
            }
            $action = $id === null ? 'stock_transaction.created' : 'stock_transaction.updated';
            $log = $this->audit->record($action, 'stock_transaction', $row->id, $actor, clinicId: $clinic->id);
            $this->audit->recordChanges($log, $changes);
        });
    }

    public function post(User $actor, Clinic $clinic, ClinicBranch $branch, int $id): void
    {
        $this->transition($actor, $clinic, $branch, $id, null);
    }

    public function reverse(User $actor, Clinic $clinic, ClinicBranch $branch, int $id, string $reason): void
    {
        $this->transition($actor, $clinic, $branch, $id, $reason);
    }

    private function transition(User $actor, Clinic $clinic, ClinicBranch $branch, int $id, ?string $reason): void
    {
        DB::transaction(function () use ($actor, $clinic, $branch, $id, $reason): void {
            $branch = ClinicBranch::where('clinic_id', $clinic->id)->sharedLock()->findOrFail($branch->id);
            $this->requireAbility($actor, $clinic, $branch, $reason === null ? 'post' : 'reverse');
            $header = $this->adjustments($clinic, $branch)->lockForUpdate()->findOrFail($id);
            if ($reason !== null && ! $header->posted_at) {
                throw ValidationException::withMessages(['status' => __('This action is invalid for the current transaction.')]);
            }
            app(StockPosting::class)->adjustment($actor, $branch, $header, $reason);
        });
    }

    private function requireAbility(User $actor, Clinic $clinic, ClinicBranch $branch, string $action): void
    {
        abort_unless($this->policy->abilities($actor, $clinic, $branch)[$action] ?? false, 403);
    }
}
