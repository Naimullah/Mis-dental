<?php

namespace App\Services\Clinics;

use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\Clinics\ClinicSetting;
use App\Models\Permissions\Permission;
use App\Models\Teeth\ToothNumberingSystem;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Teeth\ToothNumbering;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ClinicSettingsService
{
    /** Settings whose before and after values are audited. Codes, numbers and flags only. */
    private const AUDITED = [
        'online_booking_enabled', 'patient_portal_enabled', 'cross_branch_patient_access_enabled', 'require_patient_grant',
        'appointment_buffer_minutes', 'default_dental_numbering_code', 'default_paper_size',
    ];

    public function __construct(
        private readonly AuditTrail $audit,
        private readonly ToothNumbering $numbering,
    ) {}

    /**
     * The creation event of a clinic's settings row, with every starting value. Call inside the transaction that
     * created the row.
     */
    public function recordCreated(User $actor, Clinic $clinic, ClinicSetting $record): void
    {
        $this->recordEvent($actor, $clinic, 'clinic.settings_created', $record, array_fill_keys(self::AUDITED, null));
    }

    /** @param array<string, mixed> $settings */
    public function update(User $actor, Clinic $clinic, array $settings): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_CLINIC_SETTINGS);

        $this->persist($actor, $clinic, $settings, false);
    }

    /** @param array<string, mixed> $settings */
    public function updateScoped(User $actor, Clinic $clinic, array $settings): void
    {
        app(ClinicManagementAccess::class)->authorize($actor, $clinic, Permission::UPDATE_CLINIC_SETTINGS_SCOPED);

        $this->persist($actor, $clinic, $settings, true);
    }

    /** @param array<string, mixed> $settings */
    private function persist(User $actor, Clinic $clinic, array $settings, bool $scoped): void
    {
        DB::transaction(function () use ($actor, $clinic, $settings, $scoped): void {
            $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
            if ($clinic->status === ClinicStatus::Closed) {
                throw ValidationException::withMessages(['status' => __('A closed clinic cannot be changed.')]);
            }

            $code = $settings['default_dental_numbering_code'];
            $system = ToothNumberingSystem::query()->lockForUpdate()->whereKey($code)->first();
            if (! $system?->getAttribute('is_active') || ! in_array($code, $this->numbering->completeSystemCodes(), true)) {
                throw ValidationException::withMessages([
                    'default_dental_numbering_code' => __('Choose an active dental numbering system with complete mappings.'),
                ]);
            }

            $record = $clinic->settings()->firstOrNew();
            if ($scoped && ($settings['patient_portal_enabled'] ?? false) && ! $record->patient_portal_enabled) {
                throw ValidationException::withMessages([
                    'patient_portal_enabled' => __('Patient portal activation requires verified patient or guardian identity mappings.'),
                ]);
            }
            $before = $record->exists ? self::auditValues($record) : array_fill_keys(self::AUDITED, null);
            $created = ! $record->exists;
            $record->fill($settings);
            if (! $created && ! $record->isDirty()) {
                return;
            }

            if (! $record->save()) {
                throw new RuntimeException('The clinic settings write was cancelled.');
            }
            $this->recordEvent($actor, $clinic, $created ? 'clinic.settings_created' : 'clinic.settings_updated', $record, $before);
        });
    }

    /**
     * @param  array<string, string|null>  $before
     */
    private function recordEvent(User $actor, Clinic $clinic, string $action, ClinicSetting $record, array $before): void
    {
        $event = $this->audit->record($action, 'clinic_settings', $record->getKey(), $actor, clinicId: $clinic->id);
        $changes = [];
        foreach (self::auditValues($record) as $field => $value) {
            $changes[$field] = [$before[$field], $value];
        }
        $this->audit->recordChanges($event, $changes);
    }

    /** @return array<string, string> */
    private static function auditValues(ClinicSetting $record): array
    {
        $values = [];
        foreach (self::AUDITED as $field) {
            $value = $record->getAttribute($field);
            $values[$field] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }

        return $values;
    }
}
