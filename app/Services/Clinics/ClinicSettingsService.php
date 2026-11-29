<?php

namespace App\Services\Clinics;

use App\Enums\ClinicStatus;
use App\Models\Clinic;
use App\Models\Permission;
use App\Models\ToothNumberingSystem;
use App\Models\User;
use App\Services\Audit\AuditTrail;
use App\Services\Teeth\ToothNumbering;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ClinicSettingsService
{
    public function __construct(
        private readonly AuditTrail $audit,
        private readonly ToothNumbering $numbering,
    ) {}

    public function update(User $actor, Clinic $clinic, array $settings): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_CLINIC_SETTINGS);

        DB::transaction(function () use ($actor, $clinic, $settings): void {
            $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
            if ($clinic->status === ClinicStatus::Closed) {
                throw ValidationException::withMessages(['status' => __('A closed clinic cannot be changed.')]);
            }

            $code = $settings['default_dental_numbering_code'];
            $system = ToothNumberingSystem::query()->lockForUpdate()->find($code);
            if (! $system?->is_active || ! in_array($code, $this->numbering->completeSystemCodes(), true)) {
                throw ValidationException::withMessages([
                    'default_dental_numbering_code' => __('Choose an active dental numbering system with complete mappings.'),
                ]);
            }

            $record = $clinic->settings()->firstOrNew();
            $record->fill($settings);
            if ($record->exists && ! $record->isDirty()) {
                return;
            }

            if (! $record->save()) {
                throw new RuntimeException('The clinic settings write was cancelled.');
            }
            $this->audit->record('clinic.settings_updated', 'clinic_settings', $record->id, $actor, clinicId: $clinic->id);
        });
    }
}
