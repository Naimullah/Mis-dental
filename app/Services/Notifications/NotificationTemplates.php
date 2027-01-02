<?php

namespace App\Services\Notifications;

use App\Models\Clinics\Clinic;
use App\Models\Notifications\NotificationTemplate;
use App\Models\Patients\Patient;
use App\Models\Users\User;
use App\Policies\NotificationTemplatePolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class NotificationTemplates
{
    public function __construct(private NotificationTemplatePolicy $policy, private AuditTrail $audit, private NotificationRenderer $renderer) {}

    public function locales(Clinic $clinic): Builder
    {
        return $this->renderer->locales($clinic);
    }

    /** @param array<string,mixed> $data */
    public function change(User $actor, Clinic $clinic, string $action, ?int $id, array $data): int
    {
        try {
            return DB::transaction(function () use ($actor, $clinic, $action, $id, $data): int {
                abort_unless($action !== 'view' && $this->policy->allows($actor, $clinic, $action), 403);
                $templates = NotificationTemplate::where('clinic_id', $clinic->id);
                $row = $action === 'create' ? new NotificationTemplate()
                    : ($action === 'restore' ? $templates->onlyTrashed() : $templates)->lockForUpdate()->findOrFail($id);
                $row->clinic_id = $clinic->id;
                if ($action === 'create' || $action === 'update') {
                    $row->fill($data);
                }
                if ($action === 'archive' && $row->is_active) {
                    throw ValidationException::withMessages(['template' => __('Deactivate the template before archiving.')]);
                }
                if ($action !== 'archive') {
                    $this->validateTemplate($clinic, $row);
                }
                $this->checkRetention($row, $action);
                [$ok, $event] = match ($action) {
                    'archive' => [$row->delete(), 'archived'],
                    'restore' => [$row->restore(), 'restored'],
                    'create' => [$row->save(), 'created'],
                    default => [$row->save(), 'updated'],
                };
                if (! $ok) {
                    throw new RuntimeException('Template write failed.');
                }
                $this->audit->record('notification_template.'.$event, 'notification_template', $row->id, $actor, clinicId: $clinic->id);

                return $row->id;
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'notification_templates') && ! str_contains($e->getMessage(), 'notification template')) {
                throw $e;
            }
            $this->duplicate();
        }
    }

    private function duplicate(): never
    {
        throw ValidationException::withMessages(['template' => __('A template already exists for this event, channel and language.')]);
    }

    private function validateTemplate(Clinic $clinic, NotificationTemplate $row): void
    {
        if (! in_array($row->event_code, config()->array('notification-templates.events'), true)
            || ! in_array($row->channel, config()->array('notification-templates.channels'), true)) {
            throw ValidationException::withMessages(['template' => __('Check the notification template fields.')]);
        }
        if (! $this->locales($clinic)->where('l.code', $row->locale_code)->exists()) {
            throw ValidationException::withMessages(['locale_code' => __('Choose a language enabled for this clinic.')]);
        }
        foreach (['subject', 'body_template'] as $field) {
            NotificationText::render($row->$field, $field, ['clinic_name' => 'X', 'appointment_date' => 'X', 'appointment_time' => 'X']);
        }
        $query = NotificationTemplate::where('clinic_id', $clinic->id)->where('event_code', $row->event_code)
            ->where('channel', $row->channel)->where('locale_code', $row->locale_code);
        if ($row->exists) {
            $query->whereKeyNot($row->id);
        }
        if ($query->exists()) {
            $this->duplicate();
        }
    }

    private function checkRetention(NotificationTemplate $row, string $action): void
    {
        if ($action === 'create' || ($action === 'update' && ! $row->isDirty(['event_code','channel','locale_code','subject','body_template']))) {
            return;
        }
        $protected = config()->array('notification-templates.protected_events');
        if (in_array($row->getOriginal('event_code'), $protected, true) || in_array($row->event_code, $protected, true)
            || (Schema::hasTable('notification_deliveries') && $this->referenced($row))) {
            throw ValidationException::withMessages(['template' => __('This template is protected or in use.')]);
        }
    }

    private function referenced(NotificationTemplate $row): bool
    {
        foreach (['notification_template_id', 'template_id'] as $key) {
            if (Schema::hasColumns('notification_deliveries', ['clinic_id', $key])) {
                return DB::table('notification_deliveries')->where('clinic_id', $row->clinic_id)->where($key, $row->id)->exists();
            }
        }

        return true;
    }

    /**
     * Resolve for an already authorized patient context. Never send or infer consent.
     * @param array<string,string> $values
     * @return array{locale_code:string,subject:string,body:string}|null
     */
    public function forPatient(User $actor, Clinic $clinic, Patient $patient, string $event, string $channel, array $values): ?array
    {
        abort_unless($this->policy->allows($actor, $clinic, 'view') && (int) $patient->getAttribute('clinic_id') === $clinic->id, 403);
        $result = $this->renderer->render($clinic, $patient, $event, $channel, $values);
        if ($result === null) {
            return null;
        }
        unset($result['template_id']);

        return $result;
    }
}
