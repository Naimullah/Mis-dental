<?php

namespace App\Services\Clinics;

use App\Models\Clinics\Clinic;
use App\Models\Clinics\ClinicUiTranslationOverride;
use App\Models\Users\User;
use App\Policies\ClinicUiTranslationOverridePolicy;
use App\Services\Audit\AuditTrail;
use App\Support\SafeText;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ClinicUiTranslationOverrides
{
    public function __construct(
        private readonly ClinicUiTranslationOverridePolicy $policy,
        private readonly AuditTrail $audit,
        private readonly ClinicSupportedLocales $locales,
    ) {}

    /** @param array<string, string> $input */
    public function save(User $actor, Clinic $clinic, array $input, ?int $id = null, bool $legacy = false): void
    {
        DB::transaction(function () use ($actor, $clinic, $input, $id, $legacy): void {
            $clinic = $this->lockAuthorized($actor, $clinic, $legacy ? 'view' : ($id === null ? 'create' : 'update'));
            $identity = ['locale_code' => $input['locale_code'], 'translation_key' => $input['translation_key']];
            $rows = $clinic->uiTranslationOverrides()->getQuery()->withTrashed()->lockForUpdate();
            if ($id === null) {
                $entry = $rows->where($identity)->first() ?? $clinic->uiTranslationOverrides()->make($identity);
                if ($legacy) {
                    $this->policy->authorize($actor, $clinic, $entry->exists ? 'update' : 'create');
                }
                if ($entry->trashed() || ($entry->exists && ! $legacy)) {
                    throw ValidationException::withMessages(['translation_key' => __('This language and key already have a translation. Edit or restore it instead.')]);
                }
            } else {
                $entry = $rows->where($identity)->whereNull('deleted_at')->findOrFail($id);
                $this->checkVersion($entry, $input['version'] ?? '');
            }

            $this->ensureLocale($clinic, $identity['locale_code']);
            $message = $this->validateText($identity['translation_key'], $input['message_text']);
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
        DB::transaction(function () use ($actor, $clinic, $id, $decision, $version): void {
            $clinic = $this->lockAuthorized($actor, $clinic, 'review');
            if (! in_array($decision, ['approved', 'rejected'], true)) {
                throw ValidationException::withMessages(['decision' => __('Choose a review decision.')]);
            }
            $entry = $clinic->uiTranslationOverrides()->lockForUpdate()->findOrFail($id);
            $this->checkVersion($entry, $version, 'decision');
            if ($entry->review_status !== 'pending') {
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

    public function archive(User $actor, Clinic $clinic, int $id, string $version): void
    {
        DB::transaction(function () use ($actor, $clinic, $id, $version): void {
            $clinic = $this->lockAuthorized($actor, $clinic, 'delete');
            $entry = $clinic->uiTranslationOverrides()->lockForUpdate()->findOrFail($id);
            $this->checkVersion($entry, $version);
            // No child records reference overrides. Keep the row and its signed audit history.
            if (! array_key_exists($entry->translation_key, config('clinic_ui_translations'))
                || in_array($entry->translation_key, config('clinic_ui_retention.protected_keys', []), true)
                || in_array($entry->id, config('clinic_ui_retention.held_ids', []), true)) {
                throw ValidationException::withMessages(['translation_key' => __('This translation is protected and cannot be archived.')]);
            }
            if (! $entry->delete()) {
                throw new RuntimeException('The clinic translation archive was cancelled.');
            }

            $this->record($entry, $actor, 'archived');
        });
    }

    public function restore(User $actor, Clinic $clinic, int $id, string $version): void
    {
        DB::transaction(function () use ($actor, $clinic, $id, $version): void {
            $clinic = $this->lockAuthorized($actor, $clinic, 'restore');
            $entry = $clinic->uiTranslationOverrides()->getQuery()->onlyTrashed()->lockForUpdate()->findOrFail($id);
            $this->checkVersion($entry, $version);
            $this->ensureLocale($clinic, $entry->locale_code);
            $entry->message_text = $this->validateText($entry->translation_key, $entry->message_text);
            // The unique constraint reserves this identity even while archived.
            $entry->review_status = 'pending';
            $entry->reviewed_by_user_id = null;
            if (! $entry->restore()) {
                throw new RuntimeException('The clinic translation restore was cancelled.');
            }

            $this->record($entry, $actor, 'restored');
        });
    }

    private function checkVersion(ClinicUiTranslationOverride $entry, string $version, string $field = 'version'): void
    {
        if (! hash_equals($entry->reviewVersion(), $version)) {
            throw ValidationException::withMessages([$field => __('This translation changed. Refresh and try again.')]);
        }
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

    /** @return list<string> */
    private function placeholders(string $message): array
    {
        preg_match_all('/:([A-Za-z_]+)/', $message, $matches);
        $names = array_unique($matches[1]);
        sort($names);

        return $names;
    }

    private function lockAuthorized(User $actor, Clinic $clinic, string $action): Clinic
    {
        $this->policy->authorize($actor, $clinic, $action);
        $locked = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
        $this->policy->authorize($actor, $locked, $action);

        return $locked;
    }

    private function persist(ClinicUiTranslationOverride $entry, User $actor, string $event): void
    {
        if (! $entry->save()) {
            throw new RuntimeException('The clinic translation write was cancelled.');
        }

        $this->record($entry, $actor, $event);
    }

    private function record(ClinicUiTranslationOverride $entry, User $actor, string $event): void
    {
        $this->audit->record('clinic.ui_translation_'.$event, 'clinic_ui_translation', $entry->id, $actor, clinicId: $entry->clinic_id);
    }
}
