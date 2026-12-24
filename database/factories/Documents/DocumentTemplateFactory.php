<?php

namespace Database\Factories\Documents;

use App\Models\Documents\DocumentTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data only. Give clinic_id.
 *
 * @extends Factory<DocumentTemplate>
 */
class DocumentTemplateFactory extends Factory
{
    protected $model = DocumentTemplate::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $code = 'template-'.$this->faker->unique()->numberBetween(1, 999999);

        return ['code' => $code, 'name' => 'Test template', 'title' => 'Test template', 'document_type' => 'receipt',
            'locale_code' => 'en', 'paper_size' => 'A4', 'show_logo' => false, 'is_active' => true];
    }
}
