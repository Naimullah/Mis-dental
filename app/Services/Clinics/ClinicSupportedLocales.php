<?php

namespace App\Services\Clinics;

use App\Enums\ClinicLocaleAction;
use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ClinicSupportedLocales
{
    public function __construct(private readonly AuditTrail $audit) {}

    public function update(User $actor, Clinic $clinic, string $code, ClinicLocaleAction $action): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_CLINIC_SUPPORTED_LOCALES);

        DB::transaction(function () use ($actor, $clinic, $code, $action): void {
            $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
            if ($clinic->status === ClinicStatus::Closed) {
                throw ValidationException::withMessages(['action' => __('A closed clinic cannot be changed.')]);
            }

            $locale = Locale::query()->lockForUpdate()->findOrFail($code);
            $key = ['clinic_id' => $clinic->id, 'locale_code' => $code];
            $memberships = DB::table('clinic_supported_locales');
            $enabled = (bool) (clone $memberships)->where($key)->value('is_enabled');

            if ($action === ClinicLocaleAction::SetDefault) {
                if (! $enabled || ! $locale->is_active) {
                    throw ValidationException::withMessages(['action' => __('Enable this clinic language before setting it as the default.')]);
                }
                if ($clinic->default_locale_code !== $code) {
                    $this->ensureDefaultCompatibleWithBranches($clinic, $code);
                    $clinic->default_locale_code = $code;
                    if (! $clinic->save()) {
                        throw new RuntimeException('The clinic default language write was cancelled.');
                    }
                    $this->recordDefault($actor, $clinic);
                }

                return;
            }

            $enable = $action === ClinicLocaleAction::Enable;
            if ($enable === $enabled) {
                return;
            }
            if ($enable && ! $locale->is_active) {
                throw ValidationException::withMessages(['action' => __('Choose an active language.')]);
            }
            if (! $enable && ($clinic->default_locale_code === $code || $clinic->branches()->where('default_locale_code', $code)->exists())) {
                throw ValidationException::withMessages(['action' => __('Change the clinic or branch default before disabling this language.')]);
            }

            $memberships->upsert([[...$key, 'is_enabled' => $enable, 'is_default' => false]], ['clinic_id', 'locale_code'], ['is_enabled']);
            $this->audit->record($enable ? 'clinic.locale_enabled' : 'clinic.locale_disabled', 'clinic_supported_locale',
                $clinic->id.':'.$code, $actor, clinicId: $clinic->id);
        });
    }

    public function ensureDefaultCompatibleWithBranches(Clinic $clinic, string $code): void
    {
        if (DB::table('branch_supported_locales as override')
            ->join('clinic_branches as branch', 'branch.id', '=', 'override.branch_id')
            ->where('override.clinic_id', $clinic->id)->where('override.locale_code', $code)
            ->where('override.is_enabled', false)->whereNull('branch.default_locale_code')
            ->where('branch.status', '<>', 'closed')->exists()) {
            throw ValidationException::withMessages([
                'default_locale_code' => __('Enable this language at inheriting branches before setting it as the clinic default.'),
            ]);
        }
    }

    public function recordDefault(User $actor, Clinic $clinic, bool $alreadyEnabled = true): void
    {
        if (! $alreadyEnabled) {
            $this->audit->record('clinic.locale_enabled', 'clinic_supported_locale',
                $clinic->id.':'.$clinic->default_locale_code, $actor, clinicId: $clinic->id);
        }
        $this->audit->record('clinic.locale_default_changed', 'clinic_supported_locale',
            $clinic->id.':'.$clinic->default_locale_code, $actor, clinicId: $clinic->id);
    }

    public function ensureActive(string $code): void
    {
        if (! Locale::query()->lockForUpdate()->find($code)?->is_active) {
            throw ValidationException::withMessages(['default_locale_code' => __('Choose an active language.')]);
        }
    }

    public function ensureBranchLocale(int $clinicId, ?string $code): void
    {
        if ($code === null) {
            return;
        }

        $this->ensureActive($code);
        if (! DB::table('clinic_supported_locales')->where(['clinic_id' => $clinicId, 'locale_code' => $code, 'is_enabled' => true])->exists()) {
            throw ValidationException::withMessages(['default_locale_code' => __('Choose a language enabled for this clinic.')]);
        }
    }
}
