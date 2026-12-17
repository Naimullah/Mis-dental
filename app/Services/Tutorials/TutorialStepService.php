<?php

namespace App\Services\Tutorials;

use App\Models\Permissions\Permission;
use App\Models\Tutorials\TutorialStep;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Support\SafeText;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * P05.02 tutorial step management: add a step with its first language, add or edit other
 * languages, and change the step's shared settings (order, audience, active) on every
 * language at once. Nothing is deleted; steps are deactivated instead. Every change is
 * audited in the same transaction.
 */
class TutorialStepService
{
    public const CODE_PATTERN = '/\A[a-z][a-z0-9_.]{1,59}\z/';

    public function __construct(private readonly AuditTrail $audit) {}

    /** @param array<string, mixed> $input */
    public function create(User $actor, array $input): TutorialStep
    {
        $this->assertPlatformActor($actor);

        return $this->write(function () use ($actor, $input): TutorialStep {
            $data = Validator::make($this->normalize($input), [
                'step_code' => ['bail', 'required', 'string', 'regex:'.self::CODE_PATTERN, Rule::unique('tutorial_steps', 'step_code')],
                'locale_code' => $this->localeRules(),
                ...$this->textRules(),
                ...$this->settingsRules(),
            ], $this->messages())->validate();

            $step = TutorialStep::query()->create([
                'step_code' => $data['step_code'],
                'locale_code' => $data['locale_code'],
                'title' => $data['title'],
                'description' => $data['description'],
                'sort_order' => (int) $data['sort_order'],
                'applies_to_role' => $data['applies_to_role'] ?? null,
                'is_active' => (bool) ($data['is_active'] ?? true),
            ]);
            $this->audit->record('tutorial_step.created', 'tutorial_step', $step->step_code, $actor);

            return $step;
        });
    }

    /**
     * Add or edit one language of an existing step. A new language copies the step's
     * shared settings, so all languages stay in step.
     *
     * @param  array<string, mixed>  $input
     */
    public function saveLanguage(User $actor, string $stepCode, string $localeCode, array $input): TutorialStep
    {
        $this->assertPlatformActor($actor);

        return $this->write(function () use ($actor, $stepCode, $localeCode, $input): TutorialStep {
            $rows = $this->lockStep($stepCode);
            $data = Validator::make(['locale_code' => $localeCode, ...$this->normalize($input)], [
                'locale_code' => $this->localeRules(),
                ...$this->textRules(),
                'step_code' => ['missing'],
                ...array_map(fn () => ['missing'], array_flip(TutorialStep::SHARED)),
            ], $this->messages())->validate();

            $row = $rows->firstWhere('locale_code', $localeCode);
            if ($row === null) {
                $template = $rows->first();
                $row = new TutorialStep([
                    'step_code' => $stepCode,
                    'locale_code' => $localeCode,
                    'sort_order' => $template->sort_order,
                    'applies_to_role' => $template->applies_to_role,
                    'is_active' => $template->is_active,
                ]);
            }

            $row->fill(['title' => $data['title'], 'description' => $data['description']]);
            if (! $row->exists || $row->isDirty()) {
                $row->save();
                $this->audit->record('tutorial_step.language_saved', 'tutorial_step', $stepCode.':'.$localeCode, $actor);
            }

            return $row;
        });
    }

    /**
     * Change order, audience and active state on every language of the step.
     *
     * @param  array<string, mixed>  $input
     */
    public function updateSettings(User $actor, string $stepCode, array $input): void
    {
        $this->assertPlatformActor($actor);

        $this->write(function () use ($actor, $stepCode, $input): TutorialStep {
            $rows = $this->lockStep($stepCode);
            $data = Validator::make($this->normalize($input), [
                ...$this->settingsRules(),
                'is_active' => ['required', 'boolean'],
                'step_code' => ['missing'],
                'locale_code' => ['missing'],
                'title' => ['missing'],
                'description' => ['missing'],
            ], $this->messages())->validate();

            $settings = [
                'sort_order' => (int) $data['sort_order'],
                'applies_to_role' => $data['applies_to_role'] ?? null,
                'is_active' => (bool) $data['is_active'],
            ];

            $first = $rows->first();
            if ([$first->sort_order, $first->applies_to_role, $first->is_active] !== array_values($settings)) {
                DB::table('tutorial_steps')->where('step_code', $stepCode)->update($settings);
                $this->audit->record('tutorial_step.updated', 'tutorial_step', $stepCode, $actor);
            }

            return $first;
        });
    }

    /** @return Collection<int, TutorialStep> */
    private function lockStep(string $stepCode): Collection
    {
        $rows = TutorialStep::query()->where('step_code', $stepCode)->orderBy('locale_code')->lockForUpdate()->get();
        abort_if($rows->isEmpty(), 404);

        return $rows;
    }

    /** @return list<mixed> */
    private function localeRules(): array
    {
        return ['bail', 'required', 'string', 'max:20', Rule::exists('locales', 'code')
            ->where(fn (Builder $query) => $query->where('is_active', true))];
    }

    /** @return array<string, list<mixed>> */
    private function textRules(): array
    {
        return [
            'title' => ['bail', 'required', 'string', 'max:160', SafeText::rule()],
            'description' => ['bail', 'required', 'string', 'max:4000', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && ($problem = SafeText::problem(str_replace("\n", '', $value))) !== null) {
                    $fail($problem);
                }
            }],
        ];
    }

    /** @return array<string, list<mixed>> */
    private function settingsRules(): array
    {
        return [
            'sort_order' => ['required', 'integer', 'between:0,9999'],
            'applies_to_role' => ['nullable', 'string', 'max:100', Rule::exists('roles', 'code')
                ->where(fn (Builder $query) => $query->whereNull('clinic_id'))],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function normalize(array $input): array
    {
        if (is_string($input['step_code'] ?? null)) {
            $input['step_code'] = Str::lower(Str::trim($input['step_code']));
        }
        if (is_string($input['title'] ?? null)) {
            $input['title'] = SafeText::normalize($input['title']);
        }
        if (is_string($input['description'] ?? null)) {
            $input['description'] = SafeText::normalize(str_replace(["\r\n", "\r"], "\n", $input['description']));
        }
        if (($input['applies_to_role'] ?? null) === '') {
            $input['applies_to_role'] = null;
        }

        return $input;
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'step_code.regex' => __('Use lower-case letters, digits, dots or underscores, starting with a letter (for example clinic.add_branch).'),
            'locale_code.exists' => __('Choose an active language.'),
            'applies_to_role.exists' => __('Choose an existing role.'),
        ];
    }

    private function assertPlatformActor(User $actor): void
    {
        abort_unless($actor->is_active && $actor->scope === 'platform', 403);
        Gate::forUser($actor)->authorize(Permission::MANAGE_TUTORIALS);
    }

    /** @param Closure(): TutorialStep $operation */
    private function write(Closure $operation): TutorialStep
    {
        try {
            return DB::transaction($operation);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['step_code' => __('validation.unique', ['attribute' => 'step code'])]);
        }
    }
}
