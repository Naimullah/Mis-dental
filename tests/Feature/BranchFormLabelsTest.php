<?php

namespace Tests\Feature;

use App\Models\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Branch sub-screens name the rejected field as the form does, in the interface language. */
class BranchFormLabelsTest extends TestCase
{
    use RefreshDatabase;

    public function test_validation_messages_use_translated_field_names(): void
    {
        $this->withoutVite();
        DB::table('locales')->insert([
            ['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true],
            ['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true],
        ]);
        $owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $owner->id]);
        $staff = User::factory()->create(['scope' => 'clinic']);
        $this->ensureClinic(50);
        $branch = DB::table('clinic_branches')->insertGetId([
            'clinic_id' => 50, 'code' => 'ONE', 'name' => 'One', 'status' => 'draft',
            'is_main_branch' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $url = "/platform/tenants/clinics/50/branches/{$branch}";
        $this->actingAs($owner)->withSession(['locale' => 'fa-AF']);

        $this->put("{$url}/translations/fa-AF", ['display_name' => ''])->assertSessionHasErrors('display_name');
        $this->assertLabel('display_name', 'Display name');

        $this->put("{$url}/working-hours", ['shifts' => [['weekday' => 1, 'opens_at' => '', 'closes_at' => '10:00']]])
            ->assertSessionHasErrors('shifts.0.opens_at');
        $this->assertLabel('shifts.0.opens_at', 'Opens at');

        $this->post("{$url}/memberships", ['user_id' => $staff->id, 'is_primary' => false])
            ->assertSessionHasErrors('starts_at');
        $this->assertLabel('starts_at', 'Starts at');

        $this->post("{$url}/memberships", ['user_id' => $staff->id, 'is_primary' => false, 'starts_at' => '2030-01-01T09:00'])
            ->assertSessionHasNoErrors();
        $membership = DB::table('user_branch_memberships')->value('id');
        $this->post("{$url}/memberships/{$membership}/roles", [])->assertSessionHasErrors('role_id');
        $this->assertLabel('role_id', 'Role');
    }

    private function assertLabel(string $field, string $label): void
    {
        $this->assertStringContainsString(__($label, [], 'fa-AF'), session('errors')->first($field));
    }
}
