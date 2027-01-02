<?php

namespace App\Services\Clinics;

use App\Enums\BranchStatus;
use App\Enums\ClinicAction;
use App\Enums\ClinicFacilityType;
use App\Enums\ClinicOwnershipType;
use App\Enums\ClinicStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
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

    /** Fields whose old and new values are audited. */
    private const AUDITED = ['name', 'short_name', 'facility_type', 'ownership_type', 'default_locale_code', 'status'];

    public function __construct(
        private readonly MainBranchCheck $mainBranch,
        private readonly AuditTrail $audit,
        private readonly ClinicSupportedLocales $supportedLocales,
    ) {}

    /** @param array<string, mixed> $input */
    public function create(User $actor, array $input): Clinic
    {
        $this->assertPlatformActor($actor);
        Gate::forUser($actor)->authorize('create', Clinic::class);

        return $this->write(function () use ($actor, $input): Clinic {
            $data = Validator::make(self::normalize($input), self::createRules(), self::messages())->validate();

            $this->supportedLocales->ensureActive($data['default_locale_code']);
            $clinic = new Clinic;
            $clinic->code = $data['code'];
            $clinic->status = ClinicStatus::Draft;
            $clinic->fill($this->details($data));
            $this->save($clinic);
            $settings = $clinic->settings()->create();
            if (! $settings->exists) {
                throw new RuntimeException('The clinic settings write was cancelled.');
            }
            $this->recordChange($actor, $clinic, 'created', [], $clinic->only(['code', ...self::AUDITED]));
            app(ClinicSettingsService::class)->recordCreated($actor, $clinic, $settings);
            $this->createMainBranch($actor, $clinic);

            return $clinic;
        });
    }

    /** @param array<string, mixed> $input */
    public function update(User $actor, int $id, array $input): Clinic
    {
        $this->assertPlatformActor($actor);
        Gate::forUser($actor)->authorize(Permission::UPDATE_CLINICS);

        return $this->write(function () use ($actor, $id, $input): Clinic {
            $clinic = Clinic::query()->lockForUpdate()->findOrFail($id);
            if ($clinic->status === ClinicStatus::Closed) {
                throw ValidationException::withMessages(['status' => __('A closed clinic cannot be changed.')]);
            }

            $data = Validator::make(self::normalize($input), self::updateRules(), self::messages())->validate();

            $before = $clinic->only(self::AUDITED);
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
            $this->recordChange($actor, $clinic, 'updated', $before, $clinic->only(self::AUDITED));

            return $clinic;
        });
    }

    public function activate(User $actor, int $id): Clinic
    {
        return $this->apply($actor, $id, ClinicAction::Activate);
    }

    public function suspend(User $actor, int $id): Clinic
    {
        return $this->apply($actor, $id, ClinicAction::Suspend);
    }

    public function reactivate(User $actor, int $id): Clinic
    {
        return $this->apply($actor, $id, ClinicAction::Reactivate);
    }

    public function close(User $actor, int $id): Clinic
    {
        return $this->apply($actor, $id, ClinicAction::Close);
    }

    private function apply(User $actor, int $id, ClinicAction $action): Clinic
    {
        $this->assertPlatformActor($actor);
        Gate::forUser($actor)->authorize(Permission::UPDATE_CLINICS);

        return $this->write(function () use ($actor, $id, $action): Clinic {
            $clinic = Clinic::query()->lockForUpdate()->findOrFail($id);
            $from = $clinic->status;

            if (! $action->allowedFrom($from)) {
                throw ValidationException::withMessages(['status' => __('A :from clinic cannot become :to.', [
                    'from' => $from->label(),
                    'to' => $action->target()->label(),
                ])]);
            }

            if ($action->target() === ClinicStatus::Active && ! $this->mainBranch->hasActiveMainBranch($clinic)) {
                throw ValidationException::withMessages(['status' => __('Set an active main branch with a registered legal entity first.')]);
            }

            $clinic->status = $action->target();
            $this->save($clinic);
            $this->recordChange($actor, $clinic, $action->event(), ['status' => $from->value], ['status' => $clinic->status->value]);

            return $clinic;
        });
    }

    /**
     * The event with its before-and-after values. The logo key is never among them.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function recordChange(User $actor, Clinic $clinic, string $event, array $before, array $after): void
    {
        $logId = $this->audit->record("clinic.{$event}", 'clinic', $clinic->id, $actor, clinicId: $clinic->id);
        $changes = [];
        foreach ($after as $field => $value) {
            $old = $before[$field] ?? null;
            $changes[$field] = [
                $old instanceof ClinicStatus ? $old->value : $old,
                $value instanceof ClinicStatus ? $value->value : $value,
            ];
        }
        $this->audit->recordChanges($logId, $changes);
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
        app(BranchAudit::class)->record('branch.created', $actor, $branch);
    }

    /** @return array<string, list<mixed>> */
    public static function createRules(): array
    {
        return [
            'code' => ['bail', 'required', 'string', 'regex:'.self::CODE_PATTERN, Rule::unique('clinics', 'code')],
            ...self::detailRules(),
            'status' => ['prohibited'],
            'logo_storage_key' => ['prohibited'],
        ];
    }

    /** @return array<string, list<mixed>> */
    public static function updateRules(): array
    {
        return [
            'code' => ['missing'],
            ...self::detailRules(),
            'status' => ['missing'],
            'logo_storage_key' => ['missing'],
        ];
    }

    /** @return array<string, list<mixed>> */
    private static function detailRules(): array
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
    public static function normalize(array $input): array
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
    public static function messages(): array
    {
        return [
            'code.regex' => __('Use 2–32 upper-case letters, digits or hyphens, starting with a letter or digit (for example KBL-SMILE).'),
            'default_locale_code.exists' => __('Choose an active language.'),
        ];
    }

    private function assertPlatformActor(User $actor): void
    {
        abort_unless($actor->is_active && $actor->scope === 'platform', 403);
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
