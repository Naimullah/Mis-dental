<?php

namespace App\Services\Clinics;

use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\Clinics\ClinicUiTranslationOverride;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Support\SafeText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ClinicUiTranslationOverrides
{
    public function __construct(
        private readonly AuditTrail $audit,
        private readonly ClinicSupportedLocales $locales,
    ) {}

    public function save(User $actor, Clinic $clinic, array $input): void
    {
        Gate::forUser($actor)->authorize(Permission::EDIT_CLINIC_UI_TRANSLATIONS);
        $key = $input['translation_key'];
        $message = $this->validateText($key, $input['message_text']);

        DB::transaction(function () use ($actor, $clinic, $input, $key, $message): void {
            $clinic = $this->lockOpen($clinic);
            $code = $input['locale_code'];
            $this->ensureLocale($clinic, $code);
            $entry = $clinic->uiTranslationOverrides()->firstOrNew(['locale_code' => $code, 'translation_key' => $key]);
            if ($entry->exists && $entry->message_text === $message && $entry->review_status !== 'rejected') {
                return;
            }
            $entry->message_text = $message;
            $entry->review_status = 'pending';
            $entry->reviewed_by_user_id = null;
            $this->persist($entry, $actor, 'submitted');
        });
    }

    public function review(User $actor, Clinic $clinic, int $id, string $decision, string $version): void
    {
        Gate::forUser($actor)->authorize(Permission::REVIEW_CLINIC_UI_TRANSLATIONS);
        if (! in_array($decision, ['approved', 'rejected'], true)) {
            throw ValidationException::withMessages(['decision' => __('Choose a review decision.')]);
        }

        DB::transaction(function () use ($actor, $clinic, $id, $decision, $version): void {
            $clinic = $this->lockOpen($clinic);
            $entry = $clinic->uiTranslationOverrides()->lockForUpdate()->findOrFail($id);
            if ($entry->review_status !== 'pending' || ! hash_equals($entry->reviewVersion(), $version)) {
                throw ValidationException::withMessages(['decision' => __('This translation changed. Refresh it before reviewing.')]);
            }
            if ($decision === 'approved') {
                $this->ensureLocale($clinic, $entry->locale_code);
                $this->validateText($entry->translation_key, $entry->message_text);
            }
            $entry->review_status = $decision;
            $entry->reviewed_by_user_id = $actor->id;
            $this->persist($entry, $actor, $decision);
        });
    }

    private function ensureLocale(Clinic $clinic, string $code): void
    {
        try {
            $this->locales->ensureBranchLocale($clinic->id, $code);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['locale_code' => $exception->errors()['default_locale_code']]);
        }
    }

    private function validateText(string $key, string $message): string
    {
        $catalog = config('clinic_ui_translations');
        if (! array_key_exists($key, $catalog)) {
            throw ValidationException::withMessages(['translation_key' => __('Choose a supported translation key.')]);
        }

        $message = SafeText::normalize($message);
        $problem = SafeText::problem($message);
        if ($problem !== null || $message === '' || mb_strlen($message) > 1000 || strpbrk($message, '<>') !== false) {
            throw ValidationException::withMessages(['message_text' => $problem ?? __('Enter plain text with up to 1000 characters.')]);
        }
        if ($this->placeholders($message) !== $this->placeholders($catalog[$key])) {
            throw ValidationException::withMessages(['message_text' => __('Keep the same placeholders as the original message.')]);
        }

        return $message;
    }

    private function placeholders(string $message): array
    {
        preg_match_all('/:([A-Za-z_]+)/', $message, $matches);
        $names = array_unique($matches[1]);
        sort($names);

        return $names;
    }

    private function lockOpen(Clinic $clinic): Clinic
    {
        $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
        if ($clinic->status === ClinicStatus::Closed) {
            throw ValidationException::withMessages(['status' => __('A closed clinic cannot be changed.')]);
        }

        return $clinic;
    }

    private function persist(ClinicUiTranslationOverride $entry, User $actor, string $event): void
    {
        if (! $entry->save()) {
            throw new RuntimeException('The clinic translation write was cancelled.');
        }

        $this->audit->record('clinic.ui_translation_'.$event, 'clinic_ui_translation', $entry->id, $actor, clinicId: $entry->clinic_id);
    }
}
