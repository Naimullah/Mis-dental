<?php

namespace App\Services\Clinics;

use App\Enums\ClinicFacilityType;
use App\Enums\ClinicOwnershipType;
use App\Enums\ClinicStatus;
use App\Models\Clinic;
use App\Models\User;
use App\Services\Audit\AuditTrail;
use App\Support\SafeText;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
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

            $clinic = new Clinic;
            $clinic->code = $data['code'];
            $clinic->status = ClinicStatus::Draft;
            $clinic->fill($this->details($data));
            $this->save($clinic);
            if (! $clinic->settings()->create()->exists) {
                throw new RuntimeException('The clinic settings write was cancelled.');
            }
            $this->audit->record('clinic.created', 'clinic', $clinic->id, $actor);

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

            $this->save($clinic);
            $this->audit->record('clinic.updated', 'clinic', $clinic->id, $actor);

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
            }, 'clinic', $clinic->id, $actor);

            return $clinic;
        });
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
