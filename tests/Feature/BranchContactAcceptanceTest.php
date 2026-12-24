<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Branches\BranchContact;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Clinics\ClinicContactService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * T02.03, sheet step 6: a valid create and update succeed and are audited; linking another clinic's record is
 * rejected; another clinic cannot read or change rows; a user without the permission is denied (the access model
 * is a flat platform-wide gate, same as 092/093/096 — there is no narrower per-branch grant to deny separately,
 * a decision the owner made after the Step 1 inspection).
 */
class BranchContactAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $clinic50Branch;

    private int $clinic51Branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        $this->clinic50Branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'B1', 'name' => 'Branch 1']);
        $this->clinic51Branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'B2', 'name' => 'Branch 2']);
    }

    private function url(int $clinic, int $branch): string
    {
        return "/platform/tenants/clinics/{$clinic}/branches/{$branch}/contacts";
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function input(array $override = []): array
    {
        return ['contact_type' => 'phone', 'contact_value' => '+93701234567', ...$override];
    }

    public function test_a_valid_create_and_update_succeed_and_each_is_audited_by_the_signed_actor(): void
    {
        $this->actingAs($this->owner);
        $this->post($this->url(50, $this->clinic50Branch), $this->input())->assertRedirect()->assertSessionHasNoErrors();
        $contact = BranchContact::query()->sole();
        $this->assertSame(50, $contact->clinic_id);
        $this->assertSame($this->clinic50Branch, $contact->branch_id);

        $this->put($this->url(50, $this->clinic50Branch).'/'.$contact->id, $this->input(['contact_value' => '+93709876543']))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('branch_contacts', ['id' => $contact->id, 'branch_id' => $this->clinic50Branch, 'normalized_value' => '+93709876543']);

        $logs = AuditLog::where('entity_type', 'branch_contact')->orderBy('id')->get();
        $this->assertSame(['branch.contact_created', 'branch.contact_updated'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame($this->owner->id, (int) $log->actor_id);
            $this->assertSame((string) $contact->id, (string) $log->entity_id);
            $this->assertSame(50, $log->clinic_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log), 'The audit entry is signed.');
        }
        $this->assertStringNotContainsString('+93709876543', DB::table('audit_logs')->get()->toJson());
    }

    public function test_linking_another_clinics_record_is_rejected(): void
    {
        $this->actingAs($this->owner);
        app(ClinicContactService::class)->save($this->owner, Clinic::findOrFail(50), null, $this->input(),
            ClinicBranch::findOrFail($this->clinic50Branch));
        $contact = BranchContact::query()->sole();

        // The route is clinic- and branch-scoped: an id that belongs to a different clinic or branch 404s, never updates.
        $this->put($this->url(51, $this->clinic51Branch).'/'.$contact->id, $this->input(['contact_value' => '+93700000000']))
            ->assertNotFound();
        $this->assertDatabaseHas('branch_contacts', ['id' => $contact->id, 'branch_id' => $this->clinic50Branch, 'normalized_value' => '+93701234567']);

        try {
            app(ClinicContactService::class)->save($this->owner, Clinic::findOrFail(51), $contact->id, $this->input(),
                ClinicBranch::findOrFail($this->clinic51Branch));
            $this->fail('The service linked a contact to another clinic\'s branch.');
        } catch (ModelNotFoundException) {
            // The service looks the contact up scoped to the given branch, so a cross-clinic id is simply not found.
        }
        $this->assertDatabaseHas('branch_contacts', ['id' => $contact->id, 'branch_id' => $this->clinic50Branch]);

        $this->assertCount(1, AuditLog::where('entity_type', 'branch_contact')->get(), 'The rejected attempts left no extra audit record.');
    }

    public function test_another_clinic_cannot_read_or_change_the_row(): void
    {
        $this->actingAs($this->owner);
        $this->post($this->url(50, $this->clinic50Branch), $this->input())->assertSessionHasNoErrors();
        $contact = BranchContact::query()->sole();
        $this->post($this->url(51, $this->clinic51Branch), $this->input(['contact_value' => '+93709999999']))->assertSessionHasNoErrors();

        $this->get($this->url(50, $this->clinic50Branch))->assertInertia(fn ($page) => $page
            ->where('contacts.total', 1)->where('contacts.data.0.id', $contact->id));
        $this->get($this->url(51, $this->clinic50Branch))->assertNotFound();
        $this->get($this->url(50, $this->clinic51Branch))->assertNotFound();

        $this->putJson($this->url(51, $this->clinic51Branch).'/'.$contact->id, $this->input(['contact_value' => '+93700000001']))
            ->assertNotFound();
        $this->deleteJson($this->url(51, $this->clinic51Branch).'/'.$contact->id)->assertNotFound();
        $this->assertDatabaseHas('branch_contacts', ['id' => $contact->id, 'deleted_at' => null, 'normalized_value' => '+93701234567']);
    }

    public function test_a_user_without_the_permission_is_denied(): void
    {
        app(ClinicContactService::class)->save($this->owner, Clinic::findOrFail(50), null, $this->input(),
            ClinicBranch::findOrFail($this->clinic50Branch));
        $id = BranchContact::query()->sole()->id;

        $this->get($this->url(50, $this->clinic50Branch))->assertRedirect(route('login'));

        $outsider = User::factory()->create();
        $this->actingAs($outsider);
        $this->get($this->url(50, $this->clinic50Branch))->assertForbidden();
        $this->post($this->url(50, $this->clinic50Branch), $this->input())->assertForbidden();
        $this->put($this->url(50, $this->clinic50Branch).'/'.$id, $this->input())->assertForbidden();
        $this->delete($this->url(50, $this->clinic50Branch).'/'.$id)->assertForbidden();
        $this->assertDatabaseCount('branch_contacts', 1);
    }
}
