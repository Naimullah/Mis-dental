<?php

namespace App\Services\IdentityDocumentTypes;

use App\Concerns\IdentityDocumentTypeTranslationRules;
use App\Models\Countries\CountryLocale;
use App\Models\IdentityDocumentTypes\IdentityDocumentType;
use App\Models\Localization\Locale;
use App\Policies\IdentityDocumentTypeTranslationPolicy;
use App\Services\Audit\MasterDataAudit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class IdentityDocumentTypeTranslationService
{
    use IdentityDocumentTypeTranslationRules;

    private const TABLE = 'identity_document_type_translations';

    private const ENTITY = 'identity_document_type_translation';

    public function __construct(
        private readonly IdentityDocumentTypeTranslationPolicy $policy,
        private readonly MasterDataAudit $audit,
    ) {}

    /** @param list<int> $ids
     * @return array<string, mixed>
     */
    public function forPage(string $country, array $ids, string $locale): array
    {
        $abilities = $this->policy->abilities(Auth::user());
        if (! $abilities['view']) {
            return compact('abilities');
        }

        $locales = Locale::query()->where('is_active', true)->orderBy('code')
            ->get(['code', 'english_name', 'native_name', 'text_direction']);
        $default = CountryLocale::query()->where(['country_code' => $country, 'is_default' => true])->value('locale_code');
        $chain = [$locale, Str::before($locale, '-'), $default, config('app.fallback_locale')];
        $translations = $removed = $localized = [];
        $rows = DB::table(self::TABLE)->whereIn('document_type_id', $ids)
            ->whereIn('locale_code', $locales->pluck('code'))->get();

        foreach ($rows as $row) {
            $entry = ['display_name' => $row->display_name, 'help_text' => $row->help_text];
            if ($row->deleted_at === null) {
                $translations[$row->document_type_id][$row->locale_code] = $entry;
            } else {
                $removed[$row->document_type_id][$row->locale_code] = $entry;
            }
        }

        // Resolve both fields from one active row. The parent page supplies the canonical name last.
        foreach ($translations as $id => $options) {
            foreach ($chain as $code) {
                if (isset($options[$code])) {
                    $localized[$id] = $options[$code];
                    break;
                }
            }
        }

        return compact('abilities', 'locales', 'translations', 'removed', 'localized');
    }

    public function sync(IdentityDocumentType $type, mixed $input): void
    {
        if (! $this->policy->canSubmit(Auth::user(), $input)) {
            $this->audit->refused(self::ENTITY, $type->id);
            throw new AuthorizationException;
        }
        $rows = Validator::make(['translations' => is_array($input) ? $this->normalizeTranslations($input) : $input],
            $this->translationRules(), $this->translationMessages())->validate()['translations'];

        DB::transaction(function () use ($type, $rows): void {
            IdentityDocumentType::query()->lockForUpdate()->findOrFail($type->id);
            $enabled = Locale::query()->whereIn('code', array_column($rows, 'locale_code'))
                ->where('is_active', true)->orderBy('code')->lockForUpdate()->pluck('code')->all();

            foreach ($rows as $index => $row) {
                if (! in_array($row['locale_code'], $enabled, true)) {
                    throw ValidationException::withMessages(["translations.$index.locale_code" => __('Only enabled languages can have translations.')]);
                }
                $this->change($type->id, $row, $index);
            }
        }, 3);
        $type->unsetRelation('translationLocales');
    }

    /** @param array{locale_code:string, action:string, display_name?:string, help_text?:?string, expected_name?:string, expected_help?:?string} $row */
    private function change(int $id, array $row, int $index): void
    {
        $code = $row['locale_code'];
        $key = ['document_type_id' => $id, 'locale_code' => $code];
        $query = DB::table(self::TABLE)->where($key);
        $current = (clone $query)->lockForUpdate()->first();
        $action = $row['action'];
        if ($action === 'create' && $current !== null) {
            throw ValidationException::withMessages(["translations.$index.locale_code" => __('This language already has a current or removed name.')]);
        }
        if ($action !== 'create' && ($current === null || $row['expected_name'] !== $current->display_name
            || ($row['expected_help'] ?? null) !== $current->help_text
            || ($action === 'restore') !== ($current->deleted_at !== null))) {
            throw ValidationException::withMessages(["translations.$index.expected_name" => __('This translation changed. Reload the document type before saving.')]);
        }

        $name = $row['display_name'] ?? null;
        $help = $row['help_text'] ?? null;
        if ($action === 'update' && $current->display_name === $name && $current->help_text === $help) {
            return;
        }

        $values = ['display_name' => $name, 'help_text' => $help];
        if ($action === 'create') {
            DB::table(self::TABLE)->insert($key + $values);
        } elseif ($action === 'update') {
            $query->update($values);
        } else {
            // No dependents reference these translations. Keep the parent code and both retained fields intact.
            $query->update(['deleted_at' => $action === 'remove' ? now()->utc() : null]);
        }

        $event = match ($action) {
            'create' => 'created', 'update' => 'updated', 'remove' => 'removed', 'restore' => 'restored',
        };
        $restore = $action === 'restore';
        $this->audit->record(self::ENTITY, $event, "{$id}:{$code}", [
            'display_name' => [$restore ? null : $current?->display_name, $restore ? $current->display_name : $name],
            'help_text' => [$restore ? null : $current?->help_text, $restore ? $current->help_text : $help],
        ]);
    }
}
