<?php

namespace Tests\Feature;

use App\Models\Branches\BranchLicense;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Users\User;
use App\Services\Clinics\BranchLicenseService;
use App\Services\Clinics\BranchService;
use App\Services\Clinics\ClinicService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** T02.04 extra coverage: frozen clinics and branches, expiry rules, filters and sorting. */
class BranchLicenseRulesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $branch;

    private int $type;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        $this->ensureClinic(50);
        DB::table('countries')->insert(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
        $this->branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'MAIN', 'name' => 'Main', 'country_iso2' => 'AF']);
        $this->type = DB::table('license_types')->insertGetId([
            'country_code' => 'AF', 'code' => 'facility', 'name' => 'Facility', 'applies_to' => 'facility', 'is_active' => true,
        ]);
        $this->url = "/platform/tenants/clinics/50/branches/{$this->branch}/licenses";
    }

    private function add(string $number, ?string $expires, string $issued = '2000-01-01'): BranchLicense
    {
        app(BranchLicenseService::class)->save($this->owner, Clinic::findOrFail(50), ClinicBranch::findOrFail($this->branch), null, [
            'license_type_id' => $this->type, 'license_number' => $number, 'issuing_authority' => 'Authority',
            'issued_on' => $issued, 'expires_on' => $expires,
        ]);

        return BranchLicense::query()->where('license_number', $number)->sole();
    }

    public function test_an_expired_license_cannot_be_verified_but_can_be_rejected(): void
    {
        $this->actingAs($this->owner);
        $old = $this->add('OLD-1', '2001-01-01');
        $this->patchJson("{$this->url}/{$old->id}/decision", ['verification_status' => 'verified'])
            ->assertUnprocessable()->assertJsonValidationErrors('verification_status');
        $this->patchJson("{$this->url}/{$old->id}/decision", ['verification_status' => 'pending'])
            ->assertUnprocessable()->assertJsonValidationErrors('verification_status');
        $this->patch("{$this->url}/{$old->id}/decision", ['verification_status' => 'rejected'])->assertSessionHasNoErrors();
        $this->assertSame('rejected', $old->fresh()->verification_status->value);
    }

    public function test_a_closed_branch_or_clinic_freezes_licenses(): void
    {
        $this->actingAs($this->owner);
        $license = $this->add('LIC-1', '2100-01-01');
        $input = ['license_type_id' => $this->type, 'license_number' => 'LIC-2', 'issuing_authority' => 'Authority', 'issued_on' => '2025-01-01'];
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('canManage', true)->where('canVerify', true));

        app(BranchService::class)->changeStatus($this->owner, 50, $this->branch, 'closed');
        $this->postJson($this->url, $input)->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->patchJson("{$this->url}/{$license->id}/decision", ['verification_status' => 'verified'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('canManage', false)->where('canVerify', false));

        app(ClinicService::class)->close($this->owner, 50);
        $this->putJson("{$this->url}/{$license->id}", array_diff_key($input, ['license_type_id' => true]))->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame(1, BranchLicense::count());
    }

    public function test_expiry_filters_sorting_and_a_branch_without_a_country(): void
    {
        $this->actingAs($this->owner);
        $this->add('AAA-1', '2001-01-01');
        $this->add('BBB-2', today()->addDays(30)->toDateString());
        $this->add('CCC-3', null);

        $this->get($this->url)->assertInertia(fn (Assert $page) => $page
            ->where('licenses.total', 3)->where('licenses.data.0.license_number', 'AAA-1')->where('licenses.data.2.license_number', 'CCC-3'));
        $this->get($this->url.'?sort=expires_on&dir=desc')->assertInertia(fn (Assert $page) => $page
            ->where('licenses.data.0.license_number', 'BBB-2')->where('licenses.data.2.license_number', 'CCC-3'));
        $this->get($this->url.'?expiry=expired')->assertInertia(fn (Assert $page) => $page->where('licenses.total', 1));
        $this->get($this->url.'?expiry=expiring')->assertInertia(fn (Assert $page) => $page->where('licenses.total', 1)->where('licenses.data.0.license_number', 'BBB-2'));
        $this->get($this->url.'?expiry=valid')->assertInertia(fn (Assert $page) => $page->where('licenses.total', 2));
        $this->get($this->url.'?q=%25')->assertInertia(fn (Assert $page) => $page->where('licenses.total', 0));
        $this->get($this->url.'?sort=id;drop&per_page=7')->assertInertia(fn (Assert $page) => $page
            ->where('filters.sort', 'expires_on')->where('filters.per_page', 25));

        $bare = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'BARE', 'name' => 'Bare']);
        $this->postJson("/platform/tenants/clinics/50/branches/{$bare}/licenses", [
            'license_type_id' => $this->type, 'license_number' => 'X', 'issuing_authority' => 'A', 'issued_on' => '2025-01-01',
        ])->assertUnprocessable()->assertJsonValidationErrors('license_type_id');
        $this->get("/platform/tenants/clinics/50/branches/{$bare}/licenses")->assertOk()->assertInertia(fn (Assert $page) => $page->has('types', 0));
        $this->delete("{$this->url}/1")->assertRedirect();
        $this->assertSoftDeleted('branch_licenses', ['id' => 1]);
    }
}
