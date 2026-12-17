<?php

namespace App\Services\Clinics;

use App\Enums\BranchLocaleAction;
use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class BranchSupportedLocales
{
    public function __construct(
        private readonly AuditTrail $audit,
        private readonly ClinicSupportedLocales $clinicLocales,
    ) {}

    public function update(User $actor, Clinic $clinic, ClinicBranch $branch, string $code, BranchLocaleAction $action): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_BRANCH_SUPPORTED_LOCALES);

        DB::transaction(function () use ($actor, $clinic, $branch, $code, $action): void {
            $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
            $branch = $clinic->branches()->lockForUpdate()->findOrFail($branch->id);
            if ($clinic->status === ClinicStatus::Closed || $branch->status === BranchStatus::Closed) {
                throw ValidationException::withMessages(['action' => __('A closed clinic or branch cannot be changed.')]);
            }

            abort_unless($clinic->supportedLocales()->where('locales.code', $code)->exists(), 404);
            $key = ['clinic_id' => $clinic->id, 'branch_id' => $branch->id, 'locale_code' => $code];
            $overrides = DB::table('branch_supported_locales')->where($key);
            $override = $overrides->first();
            if ($action === BranchLocaleAction::SetDefault || $action === BranchLocaleAction::InheritDefault) {
                if ($action === BranchLocaleAction::InheritDefault && $branch->default_locale_code !== $code) {
                    return;
                }

                $next = $action === BranchLocaleAction::SetDefault ? $code : null;
                if ($branch->default_locale_code !== $next) {
                    $this->ensureDefaultAllowed($clinic, $branch, $next);
                    $branch->default_locale_code = $next;
                    if (! $branch->save()) {
                        throw new RuntimeException('The branch default language write was cancelled.');
                    }
                    $this->recordDefault($actor, $branch, $code);
                }

                return;
            }

            if ($action === BranchLocaleAction::Inherit) {
                if ($branch->default_locale_code === $code) {
                    throw ValidationException::withMessages(['action' => __('Change the branch default before resetting this language.')]);
                }
                if ($overrides->delete()) {
                    $this->record('inherited', $actor, $branch, $code);
                }

                return;
            }

            $enable = $action === BranchLocaleAction::Enable;
            if ($override !== null && (bool) $override->is_enabled === $enable) {
                return;
            }
            if ($enable) {
                $this->clinicLocales->ensureBranchLocale($clinic->id, $code);
            } elseif ($code === ($branch->default_locale_code ?? $clinic->default_locale_code)) {
                throw ValidationException::withMessages(['action' => __('Change the branch default before disabling this language.')]);
            }

            DB::table('branch_supported_locales')->upsert([[...$key, 'is_enabled' => $enable, 'is_default' => false]],
                ['clinic_id', 'branch_id', 'locale_code'], ['is_enabled']);
            $this->record($enable ? 'enabled' : 'disabled', $actor, $branch, $code);
        });
    }

    public function ensureDefaultAllowed(Clinic $clinic, ClinicBranch $branch, ?string $code): void
    {
        if ($code === null && $branch->status === BranchStatus::Active) {
            throw ValidationException::withMessages(['action' => __('An active branch requires an explicit default language.')]);
        }

        $effective = $code ?? $clinic->default_locale_code;
        $this->clinicLocales->ensureBranchLocale($clinic->id, $effective);
        if (DB::table('branch_supported_locales')->where([
            'clinic_id' => $clinic->id, 'branch_id' => $branch->id, 'locale_code' => $effective, 'is_enabled' => false,
        ])->exists()) {
            throw ValidationException::withMessages(['default_locale_code' => __('Enable this branch language before setting it as the default.')]);
        }
    }

    public function recordDefault(User $actor, ClinicBranch $branch, ?string $code): void
    {
        $this->record($branch->default_locale_code === null ? 'default_inherited' : 'default_changed', $actor, $branch, $code);
    }

    private function record(string $event, User $actor, ClinicBranch $branch, ?string $code): void
    {
        $this->audit->record('branch.locale_'.$event, 'branch_supported_locale',
            $branch->id.':'.$code, $actor, clinicId: $branch->clinic_id);
    }
}
