<?php

namespace App\Services\Clinics;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** T02.07 branch translations: one display name and description per branch and language. */
class BranchTranslations
{
    public function __construct(private readonly AuditTrail $audit) {}

    /** @param array{display_name: string, public_description?: ?string} $data */
    public function save(User $actor, Clinic $clinic, ClinicBranch $branch, Locale $locale, array $data): void
    {
        DB::transaction(function () use ($actor, $clinic, $branch, $locale, $data): void {
            $branch = $this->lockForChange($actor, $clinic, $branch);
            $locale = Locale::query()->lockForUpdate()->findOrFail($locale->code);
            if (! $locale->is_active) {
                throw ValidationException::withMessages(['locale_code' => __('Only enabled languages can have translations.')]);
            }

            $key = ['clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id, 'locale_code' => $locale->code];
            $values = ['display_name' => $data['display_name'], 'public_description' => $data['public_description'] ?? null];
            $previous = DB::table('branch_translations')->where($key)->whereNull('deleted_at')->first(array_keys($values));
            if ($previous !== null && (array) $previous === $values) {
                return;
            }

            DB::table('branch_translations')->upsert([[...$key, ...$values, 'deleted_at' => null]], ['branch_id', 'locale_code'], [...array_keys($values), 'deleted_at']);
            $this->record($previous === null ? 'created' : 'updated', $actor, $branch, $locale);
        });
    }

    public function remove(User $actor, Clinic $clinic, ClinicBranch $branch, Locale $locale): void
    {
        DB::transaction(function () use ($actor, $clinic, $branch, $locale): void {
            $branch = $this->lockForChange($actor, $clinic, $branch);
            if ($branch->translations()->where('locale_code', $locale->code)->delete() > 0) {
                $this->record('removed', $actor, $branch, $locale);
            }
        });
    }

    private function lockForChange(User $actor, Clinic $clinic, ClinicBranch $branch): ClinicBranch
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_BRANCH_TRANSLATIONS);
        $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
        if ($clinic->status === ClinicStatus::Closed) {
            throw ValidationException::withMessages(['status' => __('A closed clinic cannot be changed.')]);
        }
        $branch = $clinic->branches()->lockForUpdate()->findOrFail($branch->id);
        if ($branch->status === BranchStatus::Closed) {
            throw ValidationException::withMessages(['status' => __('A closed branch cannot be changed.')]);
        }

        return $branch;
    }

    private function record(string $action, User $actor, ClinicBranch $branch, Locale $locale): void
    {
        $this->audit->record('branch.translation_'.$action, 'branch_translation', $branch->id.':'.$locale->code, $actor, clinicId: $branch->clinic_id);
    }
}
