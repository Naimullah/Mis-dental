<?php

namespace Tests\Feature;

use App\Models\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** HR screens (Tables 34-40) word rejections and field names in the interface language. */
class HrFormLabelsTest extends TestCase
{
    use RefreshDatabase;

    public function test_validation_messages_are_translated_and_name_the_field(): void
    {
        $this->withoutVite();
        DB::table('locales')->insert([
            ['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true],
            ['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true],
            ['code' => 'ps-AF', 'english_name' => 'Pashto', 'text_direction' => 'RTL', 'is_active' => true],
        ]);
        $owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $owner->id]);
        $this->ensureClinic(50);
        $department = DB::table('departments')->insertGetId(['clinic_id' => 50, 'name' => 'Dental']);
        $url = '/platform/tenants/clinics/50';
        $long = str_repeat('x', 200);

        foreach (['fa-AF', 'ps-AF'] as $locale) {
            $this->actingAs($owner)->withSession(['locale' => $locale]);
            $cases = [
                ['post', "{$url}/departments", ['name' => $long], 'name', 'Name', 'validation.max.string'],
                ['post', "{$url}/departments/{$department}/positions", ['title' => $long], 'title', 'Position title', 'validation.max.string'],
                ['put', "{$url}/departments/{$department}/translations/fa-AF", ['display_name' => $long], 'display_name', 'Display name', 'validation.max.string'],
                ['post', "{$url}/employees", ['employee_no' => 'E 1'], 'employee_no', 'Employee number', 'validation.regex'],
                ['post', "{$url}/employees/1/assignments", ['starts_on' => 'soon'], 'starts_on', 'Starts on', 'validation.date_format'],
                ['post', "{$url}/dentists", ['professional_registration_no' => $long], 'professional_registration_no', 'Registration number', 'validation.max.string'],
                ['post', "{$url}/dentists/1/assignments", ['starts_on' => 'soon'], 'starts_on', 'Starts on', 'validation.date_format'],
            ];
            foreach ($cases as [$method, $path, $input, $field, $label, $rule]) {
                $this->{$method}($path, $input)->assertSessionHasErrors($field);
                $message = session('errors')->first($field);
                $this->assertStringContainsString(mb_strtolower(__($label, [], $locale)), $message, "{$locale} {$path}");
                // The wording around the field name comes from this language, not the English fallback.
                $this->assertDoesNotMatchRegularExpression('/\bfield\b|\bmust\b/', $message, "{$locale} {$rule}");
            }
        }
    }
}
