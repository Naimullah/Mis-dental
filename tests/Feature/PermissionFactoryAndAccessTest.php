<?php

namespace Tests\Feature;

use App\Models\Permissions\Permission;
use App\Models\Permissions\PermissionTranslation;
use App\Models\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PermissionFactoryAndAccessTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/security/permissions';

    public function test_factories_create_rows_that_satisfy_the_database_guards(): void
    {
        DB::table('locales')->insertOrIgnore([
            'code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true,
        ]);

        $translation = PermissionTranslation::factory()->create();

        $this->assertStringStartsWith('custom.', Permission::findOrFail($translation->permission_id)->code);
        $this->assertDatabaseHas('permission_translations', [
            'permission_id' => $translation->permission_id, 'locale_code' => 'en',
        ]);
    }

    public function test_a_user_without_access_sees_the_access_denied_page_with_status_403(): void
    {
        $this->withoutVite();

        $this->actingAs(User::factory()->create())->get(self::URL)
            ->assertForbidden()
            ->assertInertia(fn (Assert $page) => $page->component('errors/forbidden'));
        $this->getJson(self::URL)->assertForbidden()->assertJsonStructure(['message']);
    }

    public function test_a_guest_is_still_sent_to_login(): void
    {
        $this->get(self::URL)->assertRedirect(route('login'));
    }
}
