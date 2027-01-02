<?php

namespace App\Services\Tutorials;

use App\Models\Tutorials\TutorialStepTranslation;
use App\Policies\TutorialStepPolicy;
use App\Policies\TutorialStepTranslationPolicy;
use App\Models\Tutorials\TutorialStep;
use App\Models\Users\User;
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

final class TutorialStepService
{
    public const CODE_PATTERN = '/\A[a-z][a-z0-9_.]{1,39}\z/';

    public function __construct(private readonly AuditTrail $audit, private readonly TutorialStepPolicy $policy,
        private readonly TutorialStepTranslationPolicy $translations) {}

    /** @param array<string,mixed> $input */
    public function create(User $actor, array $input): TutorialStep
    {
        try {
            return DB::transaction(function () use ($actor, $input): TutorialStep {
                abort_unless($this->policy->allows($actor, 'create') && $this->translations->allows($actor, 'create'), 403);
                $data = Validator::make($this->normalize($input), [
                    'step_code' => ['bail', 'required', 'string', 'regex:'.self::CODE_PATTERN, Rule::unique('tutorial_steps', 'step_code')],
                    'locale_code' => $this->localeRules(),
                    ...$this->textRules(),
                    ...$this->settingsRules(),
                ], $this->messages())->validate();

                $step = TutorialStep::create([
                    'step_code' => $data['step_code'],
                    'sort_order' => (int) $data['sort_order'],
                    'applies_to_role' => $data['applies_to_role'] ?? '*',
                    'is_active' => (bool) ($data['is_active'] ?? true),
                ]);
                $step->translations()->create([
                    'locale_code' => $data['locale_code'], 'title' => $data['title'],
                    'description' => $data['description'],
                ]);
                $this->audit->record('tutorial_step.created', 'tutorial_step', $step->step_code, $actor);

                $this->audit->record('tutorial_step_translation.created', 'tutorial_step_translation', $step->step_code.':'.$data['locale_code'], $actor);

                return $step;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['step_code' => __('validation.unique', ['attribute' => 'step code'])]);
        }
    }

    /** @param array<string,mixed> $input */
    public function saveLanguage(User $actor, string $stepCode, string $localeCode, array $input): TutorialStepTranslation
    {
        return DB::transaction(function () use ($actor, $stepCode, $localeCode, $input): TutorialStepTranslation {
            abort_unless($this->policy->allows($actor, 'update'), 403);
            $step = $this->lockStep($stepCode);
            $row = $step->translations()->lockForUpdate()->firstOrNew(['locale_code' => $localeCode]);
            $action = $row->exists ? 'update' : 'create';
            abort_unless($this->translations->allows($actor, $action), 403);
            $data = Validator::make([...$this->normalize($input), 'locale_code' => $localeCode], [
                'locale_code' => $this->localeRules(),
                ...$this->textRules(),
                'step_code' => ['missing'],
                ...array_map(fn () => ['missing'], array_flip(TutorialStep::SHARED)),
            ], $this->messages())->validate();

            $row->fill(['title' => $data['title'], 'description' => $data['description']]);
            if (! $row->exists || $row->isDirty()) {
                $row->saveOrFail();
                $this->audit->record("tutorial_step_translation.{$action}d", 'tutorial_step_translation', $stepCode.':'.$localeCode, $actor);
            }

            return $row;
        }, 3);
    }

    /** @param array<string,mixed> $input */
    public function updateSettings(User $actor, string $stepCode, array $input): void
    {
        DB::transaction(function () use ($actor, $stepCode, $input): void {
            abort_unless($this->policy->allows($actor, 'update'), 403);
            $step = $this->lockStep($stepCode);
            $data = Validator::make($this->normalize($input), [
                ...$this->settingsRules(),
                'is_active' => ['required', 'boolean'],
                'step_code' => ['missing'],
                'locale_code' => ['missing'],
                'title' => ['missing'],
                'description' => ['missing'],
            ], $this->messages())->validate();

            $step->fill([
                'sort_order' => (int) $data['sort_order'],
                'applies_to_role' => $data['applies_to_role'] ?? '*',
                'is_active' => (bool) $data['is_active'],
            ]);
            if ($step->isDirty()) {
                $step->saveOrFail();
                $this->audit->record('tutorial_step.updated', 'tutorial_step', $stepCode, $actor);
            }
        }, 3);
    }

    public function archive(User $actor, string $stepCode): void
    {
        $this->changeArchive($actor, $stepCode, false);
    }

    public function restore(User $actor, string $stepCode): void
    {
        $this->changeArchive($actor, $stepCode, true);
    }

    private function changeArchive(User $actor, string $code, bool $restore): void
    {
        DB::transaction(function () use ($actor, $code, $restore): void {
            abort_unless($this->policy->allows($actor, $restore ? 'restore' : 'archive'), 403);
            $step = $this->lockStep($code, $restore);
            if ($step->is_active || in_array($code, TutorialStep::PROTECTED_CODES, true)
                || DB::table('tutorial_progress')->where('step_code', $code)->exists()) {
                throw ValidationException::withMessages(['step' => __('Only inactive, unprotected steps without progress can be archived or restored.')]);
            }
            if ($restore) {
                if (TutorialStep::where('step_code', $code)->exists()
                    || ($step->applies_to_role !== '*' && ! DB::table('roles')->whereNull('clinic_id')->where('code', $step->applies_to_role)->exists())
                    || ! $step->translations()->whereIn('locale_code', DB::table('locales')->select('code')->where('is_active', true))->exists()) {
                    throw ValidationException::withMessages(['step' => __('Check the step code, audience and active languages before restoring.')]);
                }
                $saved = $step->restore();
            } else {
                $saved = $step->delete();
            }
            if (! $saved) {
                throw new \RuntimeException('Tutorial lifecycle change failed.');
            }
            $this->audit->record($restore ? 'tutorial_step.restored' : 'tutorial_step.archived', 'tutorial_step', $code, $actor);
        }, 3);
    }

    private function lockStep(string $code, bool $archived = false): TutorialStep
    {
        $step = ($archived ? TutorialStep::onlyTrashed() : TutorialStep::query())->where('step_code', $code)->lockForUpdate()->first();
        abort_if($step === null, 404);

        return $step;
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
            'title' => ['bail', 'required', 'string', 'max:180', SafeText::rule()],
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
            'applies_to_role' => ['nullable', 'string', 'max:160', Rule::exists('roles', 'code')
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
        if (in_array($input['applies_to_role'] ?? null, ['', '*'], true)) {
            $input['applies_to_role'] = null;
        }

        if (($input['description'] ?? null) === '') {
            $input['description'] = null;
        }

        return $input;
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'description.required' => __('Enter a tutorial description.'),
            'step_code.regex' => __('Use lower-case letters, digits, dots or underscores, starting with a letter (for example clinic.add_branch).'),
            'locale_code.exists' => __('Choose an active language.'),
            'applies_to_role.exists' => __('Choose an existing role.'),
        ];
    }
}
