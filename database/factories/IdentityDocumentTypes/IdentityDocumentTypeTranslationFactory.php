<?php

namespace Database\Factories\IdentityDocumentTypes;

use App\Models\IdentityDocumentTypes\IdentityDocumentType;
use App\Models\IdentityDocumentTypes\IdentityDocumentTypeTranslation;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<IdentityDocumentTypeTranslation> */
final class IdentityDocumentTypeTranslationFactory extends Factory
{
    /** Supply an existing locale and a parent, or seed the default country and English first. */
    public function definition(): array
    {
        return [
            'document_type_id' => IdentityDocumentType::factory(),
            'locale_code' => 'en',
            'display_name' => fake()->words(3, true),
            'help_text' => null,
        ];
    }
}
