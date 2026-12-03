<?php

namespace App\Services\Clinics;

use App\Enums\BranchStatus;
use App\Enums\ClinicFacilityType;
use App\Enums\ClinicOwnershipType;
use App\Enums\ClinicStatus;
use App\Models\Clinic;
use App\Models\ClinicBranch;
use App\Models\Permission;
use App\Models\User;
use App\Services\Audit\AuditTrail;
use App\Support\SafeText;
use Closure;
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
 * P05.01 clinic onboarding: create (as draft), edit details, and move through
 * draft → active ⇄ suspended → closed. Every change is audited in the same transaction,
 * so a failed audit write undoes the change. Clinics are never deleted.
 */
class ClinicService
{
    public const CODE_PATTERN = '/\A[A-Z0-9][A-Z0-9-]{1,31}\z/';

    public function __construct(
        private readonly MainBranchCheck $mainBranch,
        private readonly AuditTrail $audit,
        private readonly ClinicSupportedLocales $supportedLocales,
    ) {}

    /** @param array<string, mixed> $input */
    public function create(User $actor, array $input): Clinic
    {
        $this->assertPlatformActor($actor);

        return $this->write(function () use ($actor, $input): Clinic {
            $data = Validator::make($this->normalize($input), [
                'code' => ['bail', 'required', 'string', 'regex:'.self::CODE_PATTERN, Rule::unique('clinics', 'code')],
                ...$this->detailRules(),
                'status' => ['prohibited'],
                'logo_storage_key' => ['prohibited'],
            ], $this->messages())->validate();

            $this->supportedLocales->ensureActive($data['default_locale_code']);
            $clinic = new Clinic;
            $clinic->code = $data['code'];
            $clinic->status = ClinicStatus::Draft;
            $clinic->fill($this->details($data));
            $this->save($clinic);
            if (! $clinic->settings()->create()->exists) {
                throw new RuntimeException('The clinic settings write was cancelled.');
            }
            $this->audit->record('clinic.created', 'clinic', $clinic->id, $actor, clinicId: $clinic->id);
            $this->createMainBranch($actor, $clinic);

            return $clinic;
        });
    }

    /** @param array<string, mixed> $input */
    public function update(User $actor, int $id, array $input): Clinic
    {
        $this->assertPlatformActor($actor);

        return $this->write(function () use ($actor, $id, $input): Clinic {
            $clinic = Clinic::query()->lockForUpdate()->findOrFail($id);
            if ($clinic->status === ClinicStatus::Closed) {
                throw ValidationException::withMessages(['status' => __('A closed clinic cannot be changed.')]);
            }

            $data = Validator::make($this->normalize($input), [
                'code' => ['missing'],
                ...$this->detailRules(),
                'status' => ['missing'],
                'logo_storage_key' => ['missing'],
            ], $this->messages())->validate();

            $clinic->fill($this->details($data));
            if (! $clinic->isDirty()) {
                return $clinic;
            }

            $defaultChanged = $clinic->isDirty('default_locale_code');
            $localeWasEnabled = false;
            if ($defaultChanged) {
                Gate::forUser($actor)->authorize(Permission::MANAGE_CLINIC_SUPPORTED_LOCALES);
                $this->supportedLocales->ensureActive($clinic->default_locale_code);
                $this->supportedLocales->ensureDefaultCompatibleWithBranches($clinic, $clinic->default_locale_code);
                $localeWasEnabled = $clinic->supportedLocales()->wherePivot('is_enabled', true)
                    ->where('locales.code', $clinic->default_locale_code)->exists();
            }

            $this->save($clinic);
            if ($defaultChanged) {
                $this->supportedLocales->recordDefault($actor, $clinic, $localeWasEnabled);
            }
            $this->audit->record('clinic.updated', 'clinic', $clinic->id, $actor, clinicId: $clinic->id);

            return $clinic;
        });
    }

    public function changeStatus(User $actor, int $id, mixed $status): Clinic
    {
        $this->assertPlatformActor($actor);
        $next = is_string($status) ? ClinicStatus::tryFrom($status) : null;
        if ($next === null) {
            throw ValidationException::withMessages(['status' => __('validation.in', ['attribute' => 'status'])]);
        }

        return $this->write(function () use ($actor, $id, $next): Clinic {
            $clinic = Clinic::query()->lockForUpdate()->findOrFail($id);

            if ($clinic->status === $next) {
                return $clinic;
            }

            if (! $clinic->status->canMoveTo($next)) {
                throw ValidationException::withMessages(['status' => __('A :from clinic cannot become :to.', [
                    'from' => $clinic->status->label(),
                    'to' => $next->label(),
                ])]);
            }

            if ($next === ClinicStatus::Active && ! $this->mainBranch->hasActiveMainBranch($clinic)) {
                throw ValidationException::withMessages(['status' => __('Set an active main branch with a registered legal entity first.')]);
            }

            $clinic->status = $next;
            $this->save($clinic);
            $this->audit->record('clinic.'.match ($next) {
                ClinicStatus::Active => 'activated',
                ClinicStatus::Suspended => 'suspended',
                ClinicStatus::Closed => 'closed',
                ClinicStatus::Draft => 'reset',
            }, 'clinic', $clinic->id, $actor, clinicId: $clinic->id);

            return $clinic;
        });
    }

    /** Every new clinic starts with a draft main branch; it is configured and activated through BranchService. */
    private function createMainBranch(User $actor, Clinic $clinic): void
    {
        $branch = new ClinicBranch;
        $branch->clinic_id = $clinic->id;
        $branch->code = 'MAIN';
        $branch->name = $clinic->name;
        $branch->status = BranchStatus::Draft;
        $branch->is_main_branch = true;
        if (! $branch->save()) {
            throw new RuntimeException('The main branch write was cancelled.');
        }
        $this->audit->record('branch.created', 'clinic_branch', $branch->id, $actor, clinicId: $clinic->id);
    }

    /** @return array<string, list<mixed>> */
    private function detailRules(): array
    {
        return [
            'name' => ['bail', 'required', 'string', 'max:160', SafeText::rule()],
            'short_name' => ['bail', 'nullable', 'string', 'max:80', SafeText::rule()],
            'facility_type' => ['required', 'string', Rule::in(ClinicFacilityType::values())],
            'ownership_type' => ['required', 'string', Rule::in(ClinicOwnershipType::values())],
            'default_locale_code' => ['bail', 'required', 'string', 'max:20', Rule::exists('locales', 'code')
                ->where(fn (Builder $query) => $query->where('is_active', true))],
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
            'short_name' => $data['short_name'] ?? null,
            'facility_type' => $data['facility_type'],
            'ownership_type' => $data['ownership_type'],
            'default_locale_code' => $data['default_locale_code'],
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

        foreach (['name', 'short_name'] as $field) {
            if (is_string($input[$field] ?? null)) {
                $input[$field] = SafeText::normalize($input[$field]);
            }
        }

        if (($input['short_name'] ?? null) === '') {
            $input['short_name'] = null;
        }

        return $input;
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'code.regex' => __('Use 2–32 upper-case letters, digits or hyphens, starting with a letter or digit (for example KBL-SMILE).'),
            'default_locale_code.exists' => __('Choose an active language.'),
        ];
    }

    private function assertPlatformActor(User $actor): void
    {
        abort_unless($actor->is_active && $actor->scope === 'platform', 403);
        Gate::forUser($actor)->authorize(Permission::MANAGE_CLINICS);
    }

    /** @param Closure(): Clinic $operation */
    private function write(Closure $operation): Clinic
    {
        try {
            return DB::transaction($operation);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => __('validation.unique', ['attribute' => 'code'])]);
        }
    }

    private function save(Clinic $clinic): void
    {
        if (! $clinic->save()) {
            throw new RuntimeException('The clinic write was cancelled.');
        }
    }
}
