<?php

namespace Tests\Feature;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Services\Publication\PublicationAccess;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PublicationAccessTest extends TestCase
{
    use BuildsClinicUiAdmin, BuildsExaminationFixtures, RefreshDatabase;

    public function test_withdrawal_and_unpublished_translations_are_invisible(): void
    {
        $this->clinicUiAdmin();
        DB::table('locales')->insertOrIgnore(['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true]);
        $created = ['clinic_id' => 50, 'created_at' => now('UTC'), 'status' => 'published'];
        $site = DB::table('clinic_websites')->insertGetId($created + ['primary_domain' => 'clinic.test', 'subdomain' => 'clinic',
            'default_locale_code' => 'en', 'theme_code' => 'default', 'published_at' => now('UTC')]);
        $scope = ['clinic_id' => 50, 'website_id' => $site, 'locale_code' => 'en'];
        DB::table('website_supported_locales')->insert($scope + ['is_default' => true, 'is_published' => true]);
        $page = DB::table('website_pages')->insertGetId($created + ['website_id' => $site, 'slug' => 'about', 'page_type' => 'about']);
        DB::table('website_page_translations')->insert($scope + ['page_id' => $page, 'title' => 'About', 'body_html' => 'Example', 'seo_description' => 'About']);
        $service = app(PublicationAccess::class);
        $this->assertTrue($service->visible(50, $site, 'en', 'page', $page));
        $this->assertFalse($service->visible(51, $site, 'en', 'page', $page));
        $this->assertFalse($service->visible(50, $site, 'ps-AF', 'page', $page));
        DB::table('clinic_websites')->where('id', $site)->update(['status' => 'withdrawn']);
        $this->assertFalse($service->visible(50, $site, 'en', 'page', $page));
    }

    public function test_portal_scope_booking_replay_and_expiry(): void
    {
        $f = $this->fixture(51, true);
        $other = $this->fixture(52, true);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        $identity = DB::table('portal_identities')->insertGetId(['email' => 'sample@example.test', 'password_hash' => 'disabled-for-test',
            'status' => 'active', 'created_at' => now('UTC')]);
        DB::table('patient_portal_accounts')->insert(['clinic_id' => 51, 'patient_id' => $f['patient'], 'portal_identity_id' => $identity,
            'status' => 'active', 'created_at' => now('UTC')]);
        $service = app(PublicationAccess::class);
        $this->assertTrue($service->patientLinked($identity, 51, $f['patient']));
        $this->assertFalse($service->patientLinked($identity, 52, $other['patient']));
        $this->assertFalse($service->patientLinked($identity + 1, 51, $f['patient']));
        DB::table('patient_portal_accounts')->update(['status' => 'revoked']);
        $this->assertFalse($service->patientLinked($identity, 51, $f['patient']));

        $appointment = $this->appointment($f);
        foreach (['first', 'second'] as $token) {
            DB::table('online_booking_public_tokens')->insert(['clinic_id' => 51, 'branch_id' => $f['branch'], 'appointment_id' => $appointment,
                'token_hash' => hash('sha256', $token), 'purpose' => 'confirm', 'expires_at' => now('UTC')->addMinute()]);
        }
        $this->assertFalse($service->claimBooking(51, $other['branch'], $appointment, 'confirm', 'first'));
        $this->assertFalse($service->claimBooking(51, $f['branch'], $appointment, 'cancel', 'first'));
        $this->assertTrue($service->claimBooking(51, $f['branch'], $appointment, 'confirm', 'first'));
        $this->assertFalse($service->claimBooking(51, $f['branch'], $appointment, 'confirm', 'first'));
        $this->travel(2)->minutes();
        $this->assertFalse($service->claimBooking(51, $f['branch'], $appointment, 'confirm', 'second'));
    }

    public function test_revocation_removes_download_access_even_for_a_ready_job(): void
    {
        $actor = $this->clinicUiAdmin();
        $branch = ClinicBranch::where('clinic_id', 50)->sole();
        $role = DB::table('roles')->where('code', 'clinic_admin')->value('id');
        foreach ([Permission::VIEW_CLINIC_REPORTS, Permission::VIEW_APPOINTMENTS, Permission::EXPORT_CLINIC_REPORTS] as $code) {
            $permission = Permission::where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => $permission->id]);
        }
        $job = DB::table('report_export_jobs')->insertGetId(['clinic_id' => 50, 'branch_id' => $branch->id, 'user_id' => $actor->id,
            'report_code' => 'appointments', 'filter_hash' => str_repeat('a', 64), 'format' => 'csv', 'status' => 'ready',
            'storage_key' => 'synthetic.csv', 'created_at' => now('UTC'), 'expires_at' => now('UTC')->addMinute()]);
        $service = app(PublicationAccess::class);
        $this->assertTrue($service->appointmentExport($actor, $branch, $job));
        DB::table('role_permissions')->where(['role_id' => $role, 'permission_id' => $permission->id])->delete();
        $this->assertFalse($service->appointmentExport($actor, $branch, $job));
    }

    public function test_a_revoked_device_cannot_apply_a_pending_mutation(): void
    {
        $actor = $this->clinicUiAdmin();
        $scope = ['clinic_id' => 50, 'branch_id' => ClinicBranch::where('clinic_id', 50)->sole()->id];
        $id = DB::table('offline_devices')->insertGetId($scope + ['registered_user_id' => $actor->id, 'device_public_key' => 'synthetic',
            'device_label' => 'Sample', 'status' => 'active', 'last_seen_at' => now('UTC')]);
        DB::table('offline_mutations')->insert($scope + ['actor_user_id' => $actor->id, 'device_id' => $id,
            'client_mutation_uuid' => (string) Str::uuid(), 'entity_type' => 'test', 'operation' => 'edit', 'encrypted_payload' => 'test',
            'base_row_version' => 1, 'received_at' => now('UTC')]);
        DB::table('offline_devices')->where('id', $id)->update(['status' => 'revoked', 'revoked_at' => now('UTC')]);
        $this->expectException(QueryException::class);
        DB::table('offline_mutations')->update(['status' => 'applied', 'processed_at' => now('UTC')]);
    }
}
