<?php

namespace App\Services\Clinics;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Models\Branches\BranchSetting;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class BranchSettingsService
{
    public function __construct(private readonly AuditTrail $audit) {}

    /** @return array<string, mixed> */
    public function inherited(ClinicBranch $branch): array
    {
        $clinic = $branch->clinic;
        $settings = $clinic->settings;

        return [
            'booking_buffer_minutes' => $settings->appointment_buffer_minutes ?? 0,
            'online_booking_enabled' => $settings->online_booking_enabled ?? false,
            'room_conflict_checks' => null,
            'local_calendar_code' => $branch->locale->default_calendar_code ?? $clinic->defaultLocale->default_calendar_code,
            'invoice_due_days' => null,
            'print_template_id' => null,
        ];
    }

    /** @param  array{name: string, code: string}  $data */
    public function createTemplate(User $actor, Clinic $clinic, ClinicBranch $branch, array $data): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_BRANCH_SETTINGS);

        DB::transaction(function () use ($actor, $clinic, $branch, $data): void {
            $branch = $this->lockOpenBranch($clinic, $branch);
            if (DB::table('document_templates')->where('clinic_id', $branch->clinic_id)->where('code', $data['code'])->exists()) {
                throw ValidationException::withMessages(['code' => __('This template code is already in use.')])->errorBag('template');
            }

            $id = DB::table('document_templates')->insertGetId([
                'clinic_id' => $branch->clinic_id,
                'code' => $data['code'],
                'name' => $data['name'],
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->audit->record('document_template.created', 'document_template', $id, $actor, clinicId: $branch->clinic_id);
        });
    }

    /** @param  array<string, mixed>  $overrides */
    public function update(User $actor, Clinic $clinic, ClinicBranch $branch, array $overrides): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_BRANCH_SETTINGS);

        DB::transaction(function () use ($actor, $clinic, $branch, $overrides): void {
            $branch = $this->lockOpenBranch($clinic, $branch);
            $record = $branch->settings()->firstOrNew();

            $templateId = $overrides['print_template_id'] ?? null;
            if ($templateId !== null && (int) $templateId !== $record->print_template_id
                && $this->selectableTemplates($branch)->where('id', $templateId)->lockForUpdate()->first(['id']) === null) {
                throw ValidationException::withMessages(['print_template_id' => __('Choose a print template from this clinic.')]);
            }

            $record->clinic_id = $clinic->id;
            $record->fill($overrides);
            $changes = [];
            foreach (BranchSetting::OVERRIDES as $field) {
                if ($record->isDirty($field)) {
                    $changes[$field] = [$this->auditValue($record->getOriginal($field)), $this->auditValue($record->getAttribute($field))];
                }
            }
            $inheritsAll = collect(BranchSetting::OVERRIDES)->every(fn (string $field): bool => $record->{$field} === null);
            if ((! $record->exists && $inheritsAll) || ($record->exists && ! $record->isDirty())) {
                return;
            }

            $reset = $record->exists && collect(BranchSetting::OVERRIDES)
                ->contains(fn (string $field): bool => $record->isDirty($field) && $record->{$field} === null);
            if (! $record->save()) {
                throw new RuntimeException('The branch settings write was cancelled.');
            }

            $log = $this->audit->record('branch.settings_updated', 'branch_settings', $record->id, $actor, clinicId: $clinic->id);
            $this->audit->recordChanges($log, $changes);
            if ($reset) {
                $this->audit->record('branch.settings_reset', 'branch_settings', $record->id, $actor, clinicId: $clinic->id);
            }
        });
    }

    /** Active templates of the whole clinic or of this branch; never another branch's. */
    public function selectableTemplates(ClinicBranch $branch): Builder
    {
        return DB::table('document_templates')->where('clinic_id', $branch->clinic_id)->where('is_active', true)
            ->where(fn (Builder $query) => $query->whereNull('branch_id')->orWhere('branch_id', $branch->id));
    }

    private function auditValue(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_bool($value) => $value ? 'true' : 'false',
            default => (string) $value,
        };
    }

    private function lockOpenBranch(Clinic $clinic, ClinicBranch $branch): ClinicBranch
    {
        $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
        $branch = $clinic->branches()->lockForUpdate()->findOrFail($branch->id);
        if ($clinic->status === ClinicStatus::Closed || $branch->status === BranchStatus::Closed) {
            throw ValidationException::withMessages(['status' => __('A closed clinic or branch cannot be changed.')]);
        }

        return $branch;
    }
}
