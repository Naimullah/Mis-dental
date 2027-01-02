<?php

namespace App\Services\Clinics;

use App\Enums\BranchStatus;
use App\Enums\ClinicLegalEntityStatus;
use App\Enums\ClinicStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Support\SafeText;
use Closure;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Clinic branches: create (as draft), edit details, move through
 * draft → active ⇄ suspended → closed, and choose the clinic's main branch. The clinic row is
 * locked first in every operation, so branch changes and clinic changes cannot interleave.
 * Every change is audited in the same transaction. Branches are never deleted.
 */
class BranchService
{
    public function __construct(
        private readonly BranchSupportedLocales $supportedLocales,
        private readonly BranchAudit $branchAudit,
    ) {}

    /** @param array<string, mixed> $input */
    public function create(User $actor, int $clinicId, array $input): ClinicBranch
    {
        $this->assertPlatformActor($actor);

        return $this->write(function () use ($actor, $clinicId, $input): ClinicBranch {
            $clinic = $this->openClinic($clinicId);

            $data = Validator::make($this->normalize($input), [
                'code' => ['bail', 'required', 'string', 'regex:'.ClinicService::CODE_PATTERN,
                    Rule::unique('clinic_branches', 'code')->where('clinic_id', $clinicId)],
                ...$this->detailRules($clinicId),
                'status' => ['prohibited'],
                'is_main_branch' => ['prohibited'],
                'clinic_id' => ['prohibited'],
            ], $this->messages(), $this->attributeNames())->validate();

            $branch = new ClinicBranch;
            $branch->clinic_id = $clinicId;
            $branch->code = $data['code'];
            $branch->status = BranchStatus::Draft;
            $branch->is_main_branch = false;
            $branch->fill($this->details($data));
            $this->supportedLocales->ensureDefaultAllowed($clinic, $branch, $branch->default_locale_code);
            if ($branch->isDirty('country_iso2') && $branch->addresses()->exists()) {
                throw ValidationException::withMessages(['country_iso2' => __('Branch country cannot change while addresses exist.')]);
            }
            if ($branch->isDirty('country_iso2') && $branch->licenses()->exists()) {
                throw ValidationException::withMessages(['country_iso2' => __('Branch country cannot change while licenses exist.')]);
            }
            $this->save($branch);
            $this->branchAudit->record('branch.created', $actor, $branch);

            return $branch;
        });
    }

    /** @param array<string, mixed> $input */
    public function update(User $actor, int $clinicId, int $branchId, array $input): ClinicBranch
    {
        $this->assertPlatformActor($actor);

        return $this->write(function () use ($actor, $clinicId, $branchId, $input): ClinicBranch {
            $clinic = $this->openClinic($clinicId);
            $branch = $this->lockBranch($clinicId, $branchId);
            if ($branch->status === BranchStatus::Closed) {
                throw ValidationException::withMessages(['status' => __('A closed branch cannot be changed.')]);
            }

            $data = Validator::make($this->normalize($input), [
                'code' => ['missing'],
                ...$this->detailRules($clinicId, $branch->status === BranchStatus::Active, $branch->legal_entity_id !== null),
                'status' => ['missing'],
                'is_main_branch' => ['missing'],
                'clinic_id' => ['missing'],
            ], $this->messages(), $this->attributeNames())->validate();

            $previousLocale = $branch->default_locale_code;
            $before = $this->branchAudit->snapshot($branch);
            $branch->fill($this->details($data));
            $defaultChanged = $branch->isDirty('default_locale_code');
            if ($defaultChanged) {
                Gate::forUser($actor)->authorize(Permission::MANAGE_BRANCH_SUPPORTED_LOCALES);
                $this->supportedLocales->ensureDefaultAllowed($clinic, $branch, $branch->default_locale_code);
            }
            if (! $branch->isDirty()) {
                return $branch;
            }

            $this->save($branch);
            if ($defaultChanged) {
                $this->supportedLocales->recordDefault($actor, $branch, $branch->default_locale_code ?? $previousLocale);
            }
            $this->branchAudit->record('branch.updated', $actor, $branch, $before);

            return $branch;
        });
    }

    public function changeStatus(User $actor, int $clinicId, int $branchId, mixed $status): ClinicBranch
    {
        $this->assertPlatformActor($actor);
        $next = is_string($status) ? BranchStatus::tryFrom($status) : null;
        if ($next === null) {
            throw ValidationException::withMessages(['status' => __('validation.in', ['attribute' => 'status'])]);
        }

        return $this->write(function () use ($actor, $clinicId, $branchId, $next): ClinicBranch {
            $clinic = $this->openClinic($clinicId);
            $branch = $this->lockBranch($clinicId, $branchId);

            if ($branch->status === $next) {
                return $branch;
            }

            if (! $branch->status->canMoveTo($next)) {
                throw ValidationException::withMessages(['status' => __('A :from branch cannot become :to.', [
                    'from' => $branch->status->label(),
                    'to' => $next->label(),
                ])]);
            }

            if ($next === BranchStatus::Active) {
                $this->ensureActivationPrerequisites($clinic, $branch);
            }

            if ($next !== BranchStatus::Active && $branch->is_main_branch && $clinic->status === ClinicStatus::Active) {
                throw ValidationException::withMessages(['status' => __('Make another active branch the main branch first: an active clinic needs an active main branch.')]);
            }

            $before = $this->branchAudit->snapshot($branch);
            $branch->status = $next;
            $this->save($branch);
            $this->branchAudit->record('branch.'.match ($next) {
                BranchStatus::Active => 'activated',
                BranchStatus::Suspended => 'suspended',
                BranchStatus::Closed => 'closed',
                BranchStatus::Draft => 'reset',
            }, $actor, $branch, $before);

            return $branch;
        });
    }

    /** Make an active branch the clinic's main branch; the previous main branch stops being main in the same step. */
    public function makeMain(User $actor, int $clinicId, int $branchId): ClinicBranch
    {
        $this->assertPlatformActor($actor);

        return $this->write(function () use ($actor, $clinicId, $branchId): ClinicBranch {
            $clinic = $this->openClinic($clinicId);
            $branch = $this->lockBranch($clinicId, $branchId);

            if ($branch->is_main_branch) {
                return $branch;
            }

            if ($branch->status !== BranchStatus::Active) {
                throw ValidationException::withMessages(['status' => __('Only an active branch can be the main branch.')]);
            }
            if (! $this->hasRegisteredLegalEntity($branch)) {
                throw ValidationException::withMessages(['status' => __('Assign a registered legal entity from this clinic first.')]);
            }

            $before = $this->branchAudit->snapshot($branch);
            $previousMain = ClinicBranch::query()->where('clinic_id', $clinicId)->where('is_main_branch', true)->value('id');
            ClinicBranch::query()->where('clinic_id', $clinicId)->where('is_main_branch', true)
                ->update(['is_main_branch' => false, 'updated_at' => now()]);

            $branch->is_main_branch = true;
            $this->save($branch);
            $this->branchAudit->record('branch.main_changed', $actor, $branch, $before, [
                'main_branch' => [$previousMain === null ? null : (string) $previousMain, (string) $branch->id],
            ]);

            return $branch;
        });
    }

    /** Locks the clinic and refuses changes to a closed clinic. */
    private function openClinic(int $clinicId): Clinic
    {
        $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinicId);
        if ($clinic->status === ClinicStatus::Closed) {
            throw ValidationException::withMessages(['status' => __("A closed clinic's branches cannot be changed.")]);
        }

        return $clinic;
    }

    private function lockBranch(int $clinicId, int $branchId): ClinicBranch
    {
        return ClinicBranch::query()->where('clinic_id', $clinicId)->lockForUpdate()->findOrFail($branchId);
    }

    public function ensureActivationPrerequisites(Clinic $clinic, ClinicBranch $branch): void
    {
        if (! $this->isConfigured($branch)) {
            throw ValidationException::withMessages(['status' => __("Set the branch's country, time zone, currency and language first.")]);
        }
        $this->supportedLocales->ensureDefaultAllowed($clinic, $branch, $branch->default_locale_code);
        if (! $this->hasRegisteredLegalEntity($branch)) {
            throw ValidationException::withMessages(['status' => __('Assign a registered legal entity from this clinic first.')]);
        }
    }

    private function isConfigured(ClinicBranch $branch): bool
    {
        $configuration = $branch->only(['country_iso2', 'time_zone', 'currency_code', 'default_locale_code']);

        return Validator::make(
            $configuration,
            array_intersect_key($this->detailRules($branch->clinic_id, true), $configuration),
        )->passes();
    }

    private function hasRegisteredLegalEntity(ClinicBranch $branch): bool
    {
        return $branch->legalEntity()->where('clinic_id', $branch->clinic_id)
            ->where('registration_status', ClinicLegalEntityStatus::Registered->value)->exists();
    }

    /** Field names as the signed-in user's language shows them on the form. */
    /** @return array<string, string> */
    private function attributeNames(): array
    {
        return array_map(fn (string $label): string => mb_strtolower(__($label)), [
            'code' => 'Code',
            'name' => 'Name',
            'country_iso2' => 'Country',
            'time_zone' => 'Time zone',
            'currency_code' => 'Currency',
            'default_locale_code' => 'Default language',
            'opened_on' => 'Opened on',
            'legal_entity_id' => 'Legal entity',
        ]);
    }

    /** @return array<string, list<mixed>> */
    private function detailRules(int $clinicId, bool $requireConfiguration = false, bool $hasLegalEntity = false): array
    {
        $presence = $requireConfiguration ? 'required' : 'nullable';
        $active = fn (): Closure => fn (Builder $query) => $query->where('is_active', true);

        return [
            'name' => ['bail', 'required', 'string', 'max:160', SafeText::rule()],
            'country_iso2' => ['bail', $presence, 'string', 'size:2', Rule::exists('countries', 'iso2')->where($active())],
            'time_zone' => ['bail', $presence, 'string', 'max:64', Rule::in(DateTimeZone::listIdentifiers())],
            'currency_code' => ['bail', $presence, 'string', 'size:3', Rule::exists('currencies', 'code')->where($active())],
            'default_locale_code' => ['bail', $presence, 'string', 'max:20', Rule::exists('locales', 'code')->where($active())],
            'opened_on' => ['nullable', 'date_format:Y-m-d'],
            'legal_entity_id' => ['bail', 'sometimes', $requireConfiguration && $hasLegalEntity ? 'required' : 'nullable', 'integer',
                Rule::exists('clinic_legal_entities', 'id')->where(
                    fn (Builder $entity) => $entity->where('clinic_id', $clinicId)
                        ->where('registration_status', ClinicLegalEntityStatus::Registered->value)
                )],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function details(array $data): array
    {
        return [
            'name' => $data['name'],
            'country_iso2' => $data['country_iso2'] ?? null,
            'time_zone' => $data['time_zone'] ?? null,
            'currency_code' => $data['currency_code'] ?? null,
            'default_locale_code' => $data['default_locale_code'] ?? null,
            'opened_on' => $data['opened_on'] ?? null,
            ...array_intersect_key($data, ['legal_entity_id' => true]),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function normalize(array $input): array
    {
        if (is_string($input['code'] ?? null)) {
            $input['code'] = Str::upper(Str::trim($input['code']));
        }
        if (is_string($input['name'] ?? null)) {
            $input['name'] = SafeText::normalize($input['name']);
        }
        foreach (['country_iso2', 'currency_code'] as $field) {
            if (is_string($input[$field] ?? null)) {
                $input[$field] = Str::upper(Str::trim($input[$field]));
            }
        }
        foreach (['country_iso2', 'time_zone', 'currency_code', 'default_locale_code', 'opened_on', 'legal_entity_id'] as $field) {
            if (is_string($input[$field] ?? null) && trim($input[$field]) === '') {
                $input[$field] = null;
            }
        }

        return $input;
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'code.regex' => __('Use 2–32 upper-case letters, digits or hyphens, starting with a letter or digit (for example MAIN).'),
            'code.unique' => __('This clinic already has a branch with that code.'),
            'country_iso2.exists' => __('Choose an active country.'),
            'currency_code.exists' => __('Choose an active currency.'),
            'default_locale_code.exists' => __('Choose an active language.'),
            'time_zone.in' => __('Choose a valid time zone, for example Asia/Kabul.'),
            'legal_entity_id.exists' => __('Assign a registered legal entity from this clinic first.'),
        ];
    }

    private function assertPlatformActor(User $actor): void
    {
        abort_unless($actor->is_active && $actor->scope === 'platform', 403);
    }

    /** @param Closure(): ClinicBranch $operation */
    private function write(Closure $operation): ClinicBranch
    {
        try {
            return DB::transaction($operation);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => __('validation.unique', ['attribute' => 'code'])]);
        }
    }

    private function save(ClinicBranch $branch): void
    {
        if (! $branch->save()) {
            throw new RuntimeException('The branch write was cancelled.');
        }
    }
}
