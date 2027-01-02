<?php

namespace App\Services;

use App\Enums\SubscriptionPaymentStatus as Status;
use App\Http\Requests\SubscriptionPaymentRequest;
use App\Models\Clinics\Clinic;
use App\Models\Subscriptions\ClinicSubscription;
use App\Models\Subscriptions\SubscriptionPayment;
use App\Models\Users\User;
use App\Policies\SubscriptionPaymentPolicy;
use App\Services\Audit\AuditTrail;
use App\Services\Subscriptions\PaymentAmount;
use App\Services\Subscriptions\PaymentVerifier;
use App\Services\Subscriptions\VerifiedPayment;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class SubscriptionPayments
{
    public function __construct(
        private SubscriptionPaymentPolicy $policy,
        private AuditTrail $audit,
    ) {}

    public function verificationAvailable(): bool
    {
        return app()->bound(PaymentVerifier::class);
    }

    /** @return Builder<SubscriptionPayment> */
    public function listing(User $actor, Clinic $clinic, int $term): Builder
    {
        $this->policy->authorize($actor, 'view');
        ClinicSubscription::query()->where('clinic_id', $clinic->id)->findOrFail($term);

        return $this->rows($term);
    }

    /**
     * Read decimal text from SQLite without routing it through PHP floating point.
     * @return Builder<SubscriptionPayment>
     */
    private function rows(int $term): Builder
    {
        return SubscriptionPayment::query()->where('clinic_subscription_id', $term)
            ->select(['id', 'clinic_subscription_id', 'payment_reference', 'currency_code', 'paid_at', 'status'])
            ->selectRaw('CAST(amount AS TEXT) AS amount');
    }

    private function lockTerm(User $actor, Clinic $clinic, int $term, string $action): void
    {
        $this->policy->authorize($actor, $action);
        ClinicSubscription::query()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($term);
    }

    /** @param array<string,mixed> $input */
    public function register(User $actor, Clinic $clinic, int $term, array $input): SubscriptionPayment
    {
        return DB::transaction(function () use ($actor, $clinic, $term, $input): SubscriptionPayment {
            $this->lockTerm($actor, $clinic, $term, 'create');
            $rules = SubscriptionPaymentRequest::registrationRules();
            if (array_diff_key($input, $rules)) {
                throw ValidationException::withMessages(['payment' => __('Only the named payment action is allowed.')]);
            }
            $data = Validator::make($input, $rules)->validate();
            $currency = DB::table('currencies')->where('code', $data['currency_code'])->lockForUpdate()->first();
            if (! $currency) {
                throw ValidationException::withMessages(['currency_code' => __('Choose an active currency.')]);
            }
            $amount = PaymentAmount::normalize($data['amount'], (int) $currency->minor_units);
            $key = hash('sha256', $data['idempotency_key']);
            $reference = $data['payment_reference'];
            $prior = $this->rows($term)->where('idempotency_key', $key)->first();
            if ($prior && $prior->payment_reference === $reference && $prior->currency_code === $data['currency_code']
                && $prior->amount === $amount) {
                return $prior;
            }
            if (DB::table('subscription_payments')->where('idempotency_key', $key)->orWhere('payment_reference', $reference)->exists()) {
                throw ValidationException::withMessages(['payment_reference' => __('This payment reference or retry key is already in use.')]);
            }
            if (! $currency->is_active) {
                throw ValidationException::withMessages(['currency_code' => __('Choose an active currency.')]);
            }
            $encoded = (string) DB::scalar('SELECT CAST(CAST(? AS NUMERIC) AS TEXT)', [$amount]);
            if (! PaymentAmount::matches($encoded, $amount)) {
                throw ValidationException::withMessages(['amount' => __('This amount cannot be stored exactly.')]);
            }
            $id = DB::table('subscription_payments')->insertGetId([
                'clinic_subscription_id' => $term, 'payment_reference' => $reference, 'amount' => $amount,
                'currency_code' => $data['currency_code'], 'idempotency_key' => $key,
            ]);
            $payment = $this->rows($term)->findOrFail($id);
            if (! PaymentAmount::matches((string) $payment->getRawOriginal('amount'), $amount)) {
                throw ValidationException::withMessages(['amount' => __('This amount cannot be stored exactly.')]);
            }
            $this->audit->record('subscription_payment.registered', 'subscription_payment', $id, $actor, clinicId: $clinic->id);

            return $payment;
        }, 5);
    }

    public function confirm(User $actor, Clinic $clinic, int $term, int $id): void
    {
        $this->transition($actor, $clinic, $term, $id, Status::Confirmed);
    }

    public function fail(User $actor, Clinic $clinic, int $term, int $id): void
    {
        $this->transition($actor, $clinic, $term, $id, Status::Failed);
    }

    public function reverse(User $actor, Clinic $clinic, int $term, int $id): void
    {
        $this->transition($actor, $clinic, $term, $id, Status::Reversed);
    }

    private function transition(User $actor, Clinic $clinic, int $term, int $id, Status $target): void
    {
        $this->policy->authorize($actor, 'update');
        $payment = $this->listing($actor, $clinic, $term)->findOrFail($id);
        if (! $this->verificationAvailable()) {
            throw ValidationException::withMessages(['payment' => __('Payment verification is unavailable.')]);
        }
        // The adapter only retrieves evidence. It never initiates a payment or refund.
        $event = app(PaymentVerifier::class)->verify($payment, $target);
        DB::transaction(function () use ($actor, $clinic, $term, $id, $target, $event): void {
            $this->lockTerm($actor, $clinic, $term, 'update');
            $row = $this->rows($term)->lockForUpdate()->findOrFail($id);
            if (! $event || ! $this->matches($event, $row, $target)) {
                throw ValidationException::withMessages(['payment' => __('Verified evidence does not match this payment.')]);
            }
            $eventKey = hash('sha256', $event->providerEventId);
            $timestamp = $event->occurredAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $eventTime = $event->occurredAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
            $action = 'subscription_payment.'.$target->value;
            $prior = DB::table('audit_log_changes as c')->join('audit_logs as l', 'l.id', '=', 'c.audit_log_id')
                ->join('audit_log_changes as t', 't.audit_log_id', '=', 'l.id')->where('t.field', 'provider_event_at')
                ->where('c.field', 'subscription_payment_event')->where('c.new_value', $eventKey)
                ->first(['l.entity_id', 'l.action', 'l.clinic_id', 't.new_value as event_time']);
            if ($prior && (int) $prior->entity_id === $id && (int) $prior->clinic_id === $clinic->id
                && $prior->action === $action && $prior->event_time === $eventTime) {
                return;
            }
            if ($prior || ! $row->status->permits($target)) {
                throw ValidationException::withMessages(['payment' => __('This payment transition is not allowed.')]);
            }
            $changes = ['status' => $target->value];
            if ($target === Status::Confirmed) {
                $changes['paid_at'] = $timestamp;
            }
            $changed = DB::table('subscription_payments')->where('clinic_subscription_id', $term)
                ->where('id', $id)->where('status', $row->status->value)->update($changes);
            if ($changed !== 1) {
                throw ValidationException::withMessages(['payment' => __('This payment transition is not allowed.')]);
            }
            $log = $this->audit->record($action, 'subscription_payment', $id, $actor, clinicId: $clinic->id);
            $this->audit->recordChanges($log, [
                'status' => [$row->status->value, $target->value],
                'subscription_payment_event' => [null, $eventKey],
                'provider_event_at' => [null, $eventTime],
            ]);
        }, 5);
    }

    private function matches(VerifiedPayment $event, SubscriptionPayment $row, Status $target): bool
    {
        return trim($event->providerEventId) !== '' && $event->status === $target
            && $event->subscriptionId === $row->clinic_subscription_id && $event->reference === $row->payment_reference
            && $event->currency === $row->currency_code && PaymentAmount::matches($event->amount, $row->amount)
            && $event->occurredAt <= now('UTC')
            && ($target !== Status::Reversed || ($row->paid_at && $event->occurredAt >= $row->paid_at));
    }
}
