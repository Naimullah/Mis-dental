<?php

namespace App\Services\Finance;

use App\Models\Branches\ClinicBranch;
use App\Models\Finance\PaymentMethod;
use App\Models\Users\User;
use App\Policies\PaymentMethodPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class PaymentMethodService
{
    public function __construct(
        private readonly PaymentMethodPolicy $policy,
        private readonly AuditTrail $audit,
    ) {}

    /** @return Builder<PaymentMethod> */
    public function visible(User $actor): Builder
    {
        $this->policy->authorize($actor, 'view');

        return PaymentMethod::query();
    }

    /** Active methods for patient_payments.payment_method in one authorized branch. */
    /** @return array<int, array<string, mixed>> */
    public function catalog(User $actor, ClinicBranch $branch): array
    {
        $this->policy->authorizeCatalog($actor, $branch);

        return PaymentMethod::active()->orderBy('english_name')->orderBy('code')
            ->get(['code', 'english_name'])->toArray();
    }

    /** @param array<string, mixed> $input */
    public function create(User $actor, array $input): PaymentMethod
    {
        $this->policy->authorize($actor, 'store');

        return DB::transaction(function () use ($actor, $input) {
            $data = $this->validated('store', $input);
            $method = new PaymentMethod;
            $method->code = $data['code'];
            $method->english_name = $data['english_name'];
            $method->is_active = (bool) $data['is_active'];

            return $this->persist($actor, $method, 'created');
        });
    }

    /** @param array<string, mixed> $input */
    public function update(User $actor, string $code, array $input): PaymentMethod
    {
        $this->policy->authorize($actor, 'update');

        return DB::transaction(function () use ($actor, $code, $input) {
            $method = PaymentMethod::query()->lockForUpdate()->findOrFail($code);
            $data = $this->validated('update', $input);
            $method->english_name = $data['english_name'];
            $method->is_active = (bool) $data['is_active'];

            return $this->persist($actor, $method, 'updated');
        });
    }

    public function archive(User $actor, string $code): PaymentMethod
    {
        $this->policy->authorize($actor, 'archive');

        return DB::transaction(function () use ($actor, $code) {
            $method = PaymentMethod::query()->lockForUpdate()->findOrFail($code);
            if ($method->is_active || isset(PaymentMethod::PROTECTED_METHODS[$code])) {
                throw ValidationException::withMessages(['code' => __('Only inactive, unprotected payment methods can be archived.')]);
            }
            // Retain every payment reference, including archived payments. Unknown layouts fail closed.
            if (Schema::hasTable('patient_payments') && (! Schema::hasColumn('patient_payments', 'payment_method')
                || DB::table('patient_payments')->where('payment_method', $code)->exists())) {
                throw ValidationException::withMessages(['code' => __('Payment history prevents archiving this method.')]);
            }
            $method->deleted_at = now()->utc();

            return $this->persist($actor, $method, 'archived');
        });
    }

    public function restore(User $actor, string $code): PaymentMethod
    {
        $this->policy->authorize($actor, 'restore');

        return DB::transaction(function () use ($actor, $code) {
            // The immutable primary key remains reserved while archived.
            $method = PaymentMethod::onlyTrashed()->lockForUpdate()->findOrFail($code);
            if (isset(PaymentMethod::PROTECTED_METHODS[$code]) || $method->is_active) {
                throw ValidationException::withMessages(['code' => __('This payment method cannot be restored.')]);
            }
            $method->deleted_at = null;

            return $this->persist($actor, $method, 'restored');
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validated(string $action, array $input): array
    {
        return Validator::make(PaymentMethodInput::normalize($input), PaymentMethodInput::rules($action))->validate();
    }

    private function persist(User $actor, PaymentMethod $method, string $event): PaymentMethod
    {
        if (! $method->isDirty()) {
            return $method;
        }

        $changes = [];
        foreach ($method->getDirty() as $field => $value) {
            $old = $method->getRawOriginal($field);
            $new = $field === 'is_active' ? (string) (int) $value : $value;
            $changes[$field] = [$old === null ? null : (string) $old, $new];
        }

        if (! $method->save()) {
            throw new RuntimeException('Payment method save failed.');
        }
        $log = $this->audit->record('payment_method.'.$event, 'payment_method', $method->code, $actor);
        $this->audit->recordChanges($log, $changes);

        return $method;
    }
}
