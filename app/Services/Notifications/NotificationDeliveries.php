<?php

namespace App\Services\Notifications;

use App\Enums\NotificationDeliveryStatus as Status;
use App\Models\Branches\ClinicBranch;
use App\Models\Notifications\NotificationDelivery;
use App\Models\Notifications\NotificationTemplate;
use App\Models\Users\User;
use App\Policies\NotificationDeliveryPolicy;
use App\Policies\PatientBranchAccessPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class NotificationDeliveries
{
    public function __construct(private NotificationDeliveryPolicy $policy, private PatientBranchAccessPolicy $patients,
        private DeliverySnapshot $snapshot, private AuditTrail $audit) {}

    /** @return Builder<NotificationDelivery> */
    public function visible(ClinicBranch $branch): Builder
    {
        return NotificationDelivery::where('clinic_id', $branch->clinic_id)->where('branch_id', $branch->id)
            ->whereIn('patient_id', $this->patients->clinicalPatients($branch)->select('patients.id'));
    }

    /** @param array<string,string> $data */
    public function change(User $actor, ClinicBranch $branch, string $action, ?int $id, array $data): int
    {
        try {
            return DB::transaction(function () use ($actor, $branch, $action, $id, $data): int {
                abort_unless($action !== 'view' && ($this->policy->abilities($actor, $branch)[$action] ?? false), 403);
                if ($action === 'queue') {
                    return $this->queue($actor, $branch, $data);
                }
                $row = $this->visible($branch)->lockForUpdate()->findOrFail($id);
                $next = match ($action) {
                    'accept' => Status::Sent,
                    'confirm' => Status::Delivered,
                    'cancel' => Status::Cancelled,
                    'fail' => Status::Failed,
                    default => abort(404),
                };
                $error = $data['error_code'] ?? null;
                $replay = $next === $row->status && $row->error_code === $error;
                if (! $replay && ! $row->status->allows($next)) {
                    $this->conflict();
                }
                if ($next === Status::Sent) {
                    $event = NotificationTemplate::where('clinic_id', $branch->clinic_id)->whereKey($row->template_id)
                        ->value('event_code');
                    $fresh = $this->snapshot->resolve($actor, $branch, $data['appointment_no'], (string) $event, $row->channel);
                    if (! hash_equals((string) $row->rendered_content_hash, $fresh['rendered_content_hash'])) {
                        $this->conflict();
                    }
                }
                if ($replay) {
                    return $row->id;
                }
                $changed = $this->visible($branch)->whereKey($row->id)->where('status', $row->status->value)->update([
                    'status' => $next->value,
                    'error_code' => $error,
                    'delivered_at' => $next === Status::Delivered ? now()->utc()->toDateTimeString() : null,
                ]);
                if ($changed !== 1) {
                    $this->conflict();
                }
                $this->record($actor, $branch, $row->id, $row->status, $next);

                return $row->id;
            }, 3);
        } catch (QueryException $exception) {
            // A key already used outside the visible scope must not disclose that delivery.
            if (str_contains($exception->getMessage(), 'Invalid delivery origin')
                || str_contains($exception->getMessage(), 'UNIQUE constraint failed: notification_deliveries.clinic_id, notification_deliveries.provider_ref')) {
                $this->conflict();
            }
            throw $exception;
        }
    }

    /** @param array<string,string> $data */
    private function queue(User $actor, ClinicBranch $branch, array $data): int
    {
        $ref = substr(hash('sha256', strtolower($data['request_key'])), 0, 40);
        $snapshot = $this->snapshot->resolve($actor, $branch, $data['appointment_no'], $data['event_code'], $data['channel']);
        $existing = $this->visible($branch)->where('provider_ref', $ref)->lockForUpdate()->first();
        if ($existing) {
            if (! hash_equals((string) $existing->rendered_content_hash, $snapshot['rendered_content_hash'])) {
                $this->conflict();
            }

            return $existing->id;
        }
        $id = DB::table('notification_deliveries')->insertGetId($snapshot + [
            'clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id, 'channel' => $data['channel'],
            'provider_ref' => $ref, 'status' => Status::Queued->value, 'attempted_at' => now()->utc()->toDateTimeString(),
        ]);
        $this->record($actor, $branch, $id, null, Status::Queued);

        return $id;
    }

    private function record(User $actor, ClinicBranch $branch, int $id, ?Status $from, Status $to): void
    {
        $log = $this->audit->record('notification_delivery.'.$to->value, 'notification_delivery', $id, $actor, clinicId: $branch->clinic_id);
        $this->audit->recordChanges($log, [
            'status' => [$from?->value, $to->value],
            'branch_id' => [null, (string) $branch->id],
            'simulation' => [null, in_array($to, [Status::Sent, Status::Failed, Status::Delivered], true) ? 'yes' : null],
        ]);
    }

    private function conflict(): never
    {
        throw ValidationException::withMessages(['delivery' => __('Delivery details or status changed. Refresh and check the record.')]);
    }
}
