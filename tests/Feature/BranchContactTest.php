<?php

namespace Tests\Feature;

use App\Models\Branches\BranchContact;
use App\Models\Users\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BranchContactTest extends TestCase
{
    use RefreshDatabase;

    public function test_scoped_contacts_normalize_replace_primary_and_audit_changes(): void
    {
        $this->withoutVite();
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        $first = $this->branch(50, 'FIRST');
        $second = $this->branch(50, 'SECOND');
        $base = "/platform/tenants/clinics/50/branches/{$first}/contacts";
        $other = "/platform/tenants/clinics/50/branches/{$second}/contacts";
        $input = ['contact_type' => 'email', 'contact_value' => 'Info@EXAMPLE.ORG', 'is_primary' => true];
        $this->get($base)->assertRedirect(route('login'));
        $owner = User::factory()->create();
        $this->actingAs($owner)->get($base)->assertForbidden();
        $this->post($base, $input)->assertForbidden();
        config(['role-permissions.owner_user_id' => $owner->id]);
        $this->from($base);
        $this->postJson($base, [...$input, 'branch_id' => $second])->assertUnprocessable()->assertJsonValidationErrors('branch_id');
        $this->post($base, $input)->assertSessionHasNoErrors();
        $original = BranchContact::sole();
        $this->assertSame('Info@example.org', $original->normalized_value);
        $this->assertFalse($original->is_public);
        $this->post($other, $input)->assertSessionHasNoErrors();
        $this->post($base, [...$input, 'contact_value' => 'Help@example.org', 'is_public' => true])->assertSessionHasNoErrors();
        $this->postJson($base, [...$input, 'contact_value' => 'Info@example.org'])->assertUnprocessable()->assertJsonValidationErrors('contact_value');
        $this->assertFalse($original->fresh()->is_primary);
        $this->assertDatabaseHas('branch_contacts', ['branch_id' => $first, 'contact_value' => 'Help@example.org', 'is_primary' => true]);
        $this->assertDatabaseHas('branch_contacts', ['branch_id' => $second, 'is_primary' => true]);

        $this->putJson($other.'/'.$original->id, $input)->assertNotFound();
        $this->deleteJson($other.'/'.$original->id)->assertNotFound();
        $this->get("/platform/tenants/clinics/51/branches/{$first}/contacts")->assertNotFound();
        $this->get($base.'?q=Help&type=email&visibility=public&sort=contact_value&clinic=51')->assertInertia(fn (Assert $page) => $page
            ->where('branchContactsUrl', $base)->has('contacts.data', 1)
            ->where('contacts.data.0.contact_value', 'Help@example.org')->missing('contacts.data.0.normalized_value'));
        $this->put($base.'/'.$original->id, [...$input, 'contact_value' => 'Clinic@example.org', 'is_primary' => false])->assertSessionHasNoErrors();
        $this->delete($base.'/'.$original->id)->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('branch_contacts', ['id' => $original->id, 'deleted_at' => null]);
        foreach (['created', 'updated', 'primary_changed', 'visibility_changed', 'removed'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['action' => 'branch.contact_'.$event, 'clinic_id' => 50, 'actor_id' => $owner->id]);
        }
        $this->assertStringNotContainsString('Help@example.org', DB::table('audit_logs')->get()->toJson());
        DB::table('clinic_branches')->where('id', $first)->update(['status' => 'closed']);
        $this->postJson($base, $input)->assertUnprocessable()->assertJsonValidationErrors('status');
        DB::table('clinics')->where('id', 50)->update(['status' => 'closed']);
        $this->postJson($other, $input)->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_database_protects_contact_identity_uniqueness_and_branch_ownership(): void
    {
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        $branch = $this->branch(50, 'FIRST');
        $other = $this->branch(50, 'SECOND');
        $record = ['clinic_id' => 50, 'branch_id' => $branch, 'contact_type' => 'phone',
            'contact_value' => '+93701234567', 'normalized_value' => '+93701234567', 'is_primary' => true, 'created_at' => now()];
        $id = DB::table('branch_contacts')->insertGetId($record);
        $row = DB::table('branch_contacts')->where('id', $id);
        foreach ([
            fn () => DB::table('branch_contacts')->insert([...$record, 'clinic_id' => 51]),
            fn () => DB::table('branch_contacts')->insert([...$record, 'is_primary' => false]),
            fn () => DB::table('branch_contacts')->insert([...$record, 'normalized_value' => '+93701234568']),
            fn () => (clone $row)->update(['branch_id' => $other]),
            fn () => (clone $row)->update(['created_at' => '2000-01-01 00:00:00']),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('Expected an invalid branch contact write to fail.');
            } catch (QueryException) {
                $this->assertDatabaseHas('branch_contacts', ['id' => $id, 'branch_id' => $branch]);
            }
        }
    }

    private function branch(int $clinic, string $code): int
    {
        return DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => $code, 'name' => $code]);
    }
}
