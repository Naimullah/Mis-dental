<?php

namespace Database\Factories\ConsentTemplates;

use App\Models\ConsentTemplates\ConsentTemplate;
use App\Models\ConsentTemplates\ConsentTemplateVersion;
use App\Models\Users\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/**
 * Synthetic rows only: the hash is of a placeholder, and no text file is written. Needs a `locales` row for the
 * chosen locale (default `en`).
 *
 * @extends Factory<ConsentTemplateVersion>
 */
class ConsentTemplateVersionFactory extends Factory
{
    public function definition(): array
    {
        $versionCode = fake()->unique()->regexify('V[0-9]{8}');
        $template = ConsentTemplate::factory();

        return [
            'clinic_id' => fn (array $attributes) => (int) DB::table('consent_templates')->where('id', $attributes['template_id'])->value('clinic_id'),
            'template_id' => $template,
            'locale_code' => 'en',
            'version_code' => $versionCode,
            'text_hash' => hash('sha256', 'Synthetic placeholder '.$versionCode),
            'content_storage_key' => 'consent-templates/test/'.$versionCode.'.txt',
            'effective_from' => '2026-01-01',
            'effective_to' => null,
            'created_by' => User::factory(),
        ];
    }

    public function forTemplate(ConsentTemplate $template): static
    {
        return $this->state(['template_id' => $template->getKey(), 'clinic_id' => $template->clinic_id]);
    }
}
