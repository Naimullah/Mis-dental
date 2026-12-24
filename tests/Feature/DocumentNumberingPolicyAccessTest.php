<?php

namespace Tests\Feature;

use App\Models\Branches\ClinicBranch;
use App\Models\DocumentNumberingPolicies\DocumentNumberingPolicy;
use App\Models\DocumentNumberSequences\DocumentNumberSequence;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DocumentNumberingPolicyAccessTest extends TestCase
{
    use RefreshDatabase;

    private const ALL = [
        Permission::VIEW_DOCUMENT_NUMBERING_POLICIES, Permission::CREATE_DOCUMENT_NUMBERING_POLICIES, Permission::UPDATE_DOCUMENT_NUMBERING_POLICIES,
        Permission::ARCHIVE_DOCUMENT_NUMBERING_POLICIES, Permission::RESTORE_DOCUMENT_NUMBERING_POLICIES,
    ];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    private function url(ClinicBranch $branch, string $suffix = ''): string
    {
        return "/clinics/{$branch->clinic_id}/branches/{$branch->id}/document-numbering-policies{$suffix}";
    }

    private function newBranch(int $clinic, bool $main = false): ClinicBranch
    {
        $this->ensureClinic($clinic);

        return ClinicBranch::query()->findOrFail(DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => 'B'.random_int(10, 99999), 'name' => 'Test branch',
            'is_main_branch' => $main ? 1 : 0, 'status' => 'draft']));
    }

    /** @param list<string>|null $permissions @return array{0: User, 1: ClinicBranch} */
    private function staff(int $clinic, ?array $permissions = null, ?ClinicBranch $branch = null): array
    {
        $branch ??= $this->newBranch($clinic);
        $user = User::factory()->create(['scope' => 'clinic']);
        $this->grant($user, $branch, $permissions);

        return [$user, $branch];
    }

    /** @param list<string>|null $permissions */
    private function grant(User $user, ClinicBranch $branch, ?array $permissions = null): void
    {
        $member = DB::table('user_branch_memberships')->insertGetId([
            'clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id, 'user_id' => $user->id,
            'starts_at' => now()->subDay()->utc()->format('Y-m-d H:i:s'), 'status' => 'active',
        ]);
        $role = DB::table('roles')->insertGetId(['code' => 'num_'.$member, 'name' => 'Numbering staff', 'scope' => 'clinic', 'clinic_id' => $branch->clinic_id, 'is_system' => false]);
        foreach ($permissions ?? self::ALL as $code) {
            $permission = Permission::query()->where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        }
        DB::table('user_branch_roles')->insert(['membership_id' => $member, 'role_id' => $role, 'assigned_by' => User::factory()->create()->id]);
    }

    /** @param array<string, mixed> $over @return array<string, mixed> */
    private function body(array $over = []): array
    {
        return array_merge(['document_type' => 'invoice', 'scope' => 'branch', 'prefix' => 'INV', 'include_year' => true, 'number_width' => 6, 'reset_period' => 'yearly'], $over);
    }

    /** @param array<string, mixed> $over */
    private function policy(ClinicBranch $branch, ?bool $wide = false, array $over = []): DocumentNumberingPolicy
    {
        return DocumentNumberingPolicy::factory()->forClinic($branch->clinic_id, $wide ? null : $branch->id)->state($over)->create();
    }

    private function audits(string $event): int
    {
        return DB::table('audit_logs')->where('action', 'document_numbering_policy.'.$event)->count();
    }

    public function test_policy_lifecycle_is_audited_at_every_step(): void
    {
        [$user, $branch] = $this->staff(41);
        $this->actingAs($user);

        $this->postJson($this->url($branch), $this->body())->assertRedirect();
        $policy = DocumentNumberingPolicy::firstOrFail();
        $this->assertFalse($policy->is_active);
        $this->assertSame($branch->id, $policy->branch_id);
        $this->assertSame(1, $this->audits('created'));
        $changes = DB::table('audit_log_changes')->join('audit_logs', 'audit_logs.id', '=', 'audit_log_changes.audit_log_id')
            ->where('audit_logs.action', 'document_numbering_policy.created')->pluck('new_value', 'field');
        $this->assertSame('INV', $changes['prefix']);
        $this->assertSame('branch', $changes['scope']);
        $this->assertSame('0', $changes['is_active']);

        $this->putJson($this->url($branch, "/{$policy->id}"), ['prefix' => 'IV2', 'include_year' => false, 'number_width' => 8, 'reset_period' => 'never'])->assertRedirect();
        $this->assertSame(['IV2', false, 8, 'never'], [$policy->fresh()->prefix, $policy->fresh()->include_year, $policy->fresh()->number_width, $policy->fresh()->reset_period->value]);
        $this->putJson($this->url($branch, "/{$policy->id}"), ['prefix' => 'IV2', 'include_year' => false, 'number_width' => 8, 'reset_period' => 'never'])->assertRedirect();
        $this->assertSame(1, $this->audits('updated'));

        $this->patchJson($this->url($branch, "/{$policy->id}/activate"))->assertRedirect();
        $this->assertTrue($policy->fresh()->is_active);
        $this->patchJson($this->url($branch, "/{$policy->id}/activate"))->assertStatus(422);
        $this->patchJson($this->url($branch, "/{$policy->id}/archive"))->assertStatus(422)->assertJsonValidationErrors('policy');
        $this->patchJson($this->url($branch, "/{$policy->id}/deactivate"))->assertRedirect();
        $this->patchJson($this->url($branch, "/{$policy->id}/archive"))->assertRedirect();
        $this->assertSoftDeleted('document_numbering_policies', ['id' => $policy->id]);
        $this->patchJson($this->url($branch, "/{$policy->id}/restore"))->assertRedirect();
        $this->assertFalse($policy->fresh()->is_active);

        foreach (['activated', 'deactivated', 'archived', 'restored'] as $event) {
            $this->assertSame(1, $this->audits($event), $event);
        }
        $this->assertSame(6, DB::table('audit_logs')->where('action', 'like', 'document_numbering_policy.%')->count());
    }

    public function test_validation_rejects_bad_input_and_fixed_fields(): void
    {
        [$user, $branch] = $this->staff(41);
        $this->actingAs($user);

        foreach ([
            ['document_type', 'voucher'], ['document_type', null], ['scope', 'everywhere'], ['scope', null], ['prefix', 'inv'], ['prefix', ''], ['prefix', '-INV'],
            ['prefix', 'IN V'], ['prefix', str_repeat('A', 21)], ['prefix', ['INV']], ['include_year', 'maybe'], ['include_year', null], ['number_width', 2],
            ['number_width', 13], ['number_width', 'six'], ['reset_period', 'monthly'], ['reset_period', null],
        ] as [$field, $value]) {
            $this->postJson($this->url($branch), $this->body([$field => $value]))->assertStatus(422)->assertJsonValidationErrors($field);
        }
        $this->postJson($this->url($branch), $this->body(['include_year' => false, 'reset_period' => 'yearly']))->assertStatus(422)->assertJsonValidationErrors('include_year');
        $this->assertSame(0, DocumentNumberingPolicy::count());

        $this->postJson($this->url($branch), $this->body())->assertRedirect();
        $this->postJson($this->url($branch), $this->body(['prefix' => 'IV9']))->assertStatus(422)->assertJsonValidationErrors('document_type');
        $policy = DocumentNumberingPolicy::firstOrFail();
        $update = ['prefix' => 'INV', 'include_year' => true, 'number_width' => 6, 'reset_period' => 'yearly'];
        foreach ([['document_type', 'receipt'], ['scope', 'clinic'], ['is_active', true], ['clinic_id', 99], ['branch_id', null]] as [$field, $value]) {
            $response = $this->putJson($this->url($branch, "/{$policy->id}"), $update + [$field => $value]);
            if (in_array($field, ['document_type', 'scope'], true)) {
                $response->assertStatus(422)->assertJsonValidationErrors($field);
            }
            $this->assertFalse($policy->fresh()->is_active);
            $this->assertSame($branch->id, $policy->fresh()->branch_id);
            $this->assertSame('invoice', $policy->fresh()->document_type->value);
        }
    }

    public function test_clinic_wide_policies_need_the_permission_at_the_main_branch(): void
    {
        $main = $this->newBranch(41, true);
        $other = $this->newBranch(41);
        [$mainUser] = $this->staff(41, null, $main);
        [$branchUser] = $this->staff(41, null, $other);
        $this->actingAs($branchUser);
        $this->postJson($this->url($other), $this->body(['scope' => 'clinic']))->assertForbidden();
        $this->assertSame(0, DocumentNumberingPolicy::count());

        $this->actingAs($mainUser);
        $this->postJson($this->url($main), $this->body(['scope' => 'clinic']))->assertRedirect();
        $wide = DocumentNumberingPolicy::firstOrFail();
        $this->assertNull($wide->branch_id);
        $this->assertSame(1, $this->audits('created'));

        $this->actingAs($branchUser);
        $this->getJson($this->url($other))->assertOk()->assertJsonPath('data.0.id', $wide->id)->assertJsonPath('data.0.scope', 'clinic');
        $update = ['prefix' => 'XX', 'include_year' => true, 'number_width' => 6, 'reset_period' => 'yearly'];
        $this->putJson($this->url($other, "/{$wide->id}"), $update)->assertForbidden();
        foreach (['activate', 'deactivate', 'archive'] as $action) {
            $this->patchJson($this->url($other, "/{$wide->id}/{$action}"))->assertForbidden();
        }
        $gone = DocumentNumberingPolicy::factory()->forClinic(41)->ofType('receipt', 'RC')->create();
        DB::table('document_numbering_policies')->where('id', $gone->id)->update(['deleted_at' => now()->format('Y-m-d H:i:s')]);
        $this->patchJson($this->url($other, "/{$gone->id}/restore"))->assertForbidden();
        $this->assertSoftDeleted('document_numbering_policies', ['id' => $gone->id]);
        $this->assertSame('INV', $wide->fresh()->prefix);
        $this->assertFalse($wide->fresh()->is_active);

        // The branch user still manages the branch's own policy, which overrides the clinic one for that branch.
        $this->postJson($this->url($other), $this->body(['prefix' => 'OT-INV']))->assertRedirect();
        $this->assertSame(2, DocumentNumberingPolicy::count());
        $this->assertSame(3, DocumentNumberingPolicy::withTrashed()->count());

        // The main-branch user also needs the permission at the route branch, and a main-branch user sees only the clinic-wide rows.
        $this->actingAs($mainUser);
        $this->getJson($this->url($main))->assertOk()->assertJsonCount(1, 'data');
        $this->patchJson($this->url($main, "/{$wide->id}/activate"))->assertRedirect();
        $this->assertTrue($wide->fresh()->is_active);
    }

    public function test_clinic_wide_changes_are_refused_when_the_clinic_has_no_main_branch(): void
    {
        [$user, $branch] = $this->staff(41);
        $this->actingAs($user);
        $this->postJson($this->url($branch), $this->body(['scope' => 'clinic']))->assertForbidden();
        $wide = DocumentNumberingPolicy::factory()->forClinic(41)->create();
        $this->patchJson($this->url($branch, "/{$wide->id}/activate"))->assertForbidden();
        $this->assertFalse($wide->fresh()->is_active);
    }

    public function test_access_is_branch_and_clinic_scoped_and_default_deny(): void
    {
        [$user, $branch] = $this->staff(41);
        $sibling = $this->newBranch(41);
        $foreign = $this->newBranch(42);
        $mine = $this->policy($branch);
        $theirs = $this->policy($sibling);
        $foreignPolicy = $this->policy($foreign);

        $this->getJson($this->url($branch))->assertUnauthorized();
        $this->actingAs(User::factory()->create(['scope' => 'clinic']));
        $this->getJson($this->url($branch))->assertForbidden();
        $this->postJson($this->url($branch), $this->body())->assertForbidden();

        $this->actingAs($user);
        $this->getJson($this->url($sibling))->assertForbidden();
        $this->postJson($this->url($sibling), $this->body())->assertForbidden();
        $this->getJson("/clinics/42/branches/{$foreign->id}/document-numbering-policies")->assertForbidden();
        $this->getJson("/clinics/42/branches/{$branch->id}/document-numbering-policies")->assertNotFound();
        $this->getJson($this->url($branch))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $mine->id)
            ->assertHeader('Cache-Control', 'no-store, private');

        $update = ['prefix' => 'ZZ', 'include_year' => true, 'number_width' => 6, 'reset_period' => 'yearly'];
        foreach ([$theirs, $foreignPolicy] as $other) {
            $this->putJson($this->url($branch, "/{$other->id}"), $update)->assertNotFound();
            foreach (['activate', 'deactivate', 'archive', 'restore'] as $action) {
                $this->patchJson($this->url($branch, "/{$other->id}/{$action}"))->assertNotFound();
            }
            $this->assertSame('INV', $other->fresh()->prefix);
        }
        $this->deleteJson($this->url($branch, "/{$mine->id}"))->assertStatus(405);
        $this->assertSame(3, DocumentNumberingPolicy::count());
    }

    public function test_each_action_needs_its_own_permission(): void
    {
        [$viewer, $branch] = $this->staff(41, [Permission::VIEW_DOCUMENT_NUMBERING_POLICIES]);
        $policy = $this->policy($branch);
        $archived = $this->policy($branch, false, ['document_type' => 'receipt', 'prefix' => 'RC']);
        DB::table('document_numbering_policies')->where('id', $archived->id)->update(['deleted_at' => now()->format('Y-m-d H:i:s')]);
        $this->actingAs($viewer);
        $this->getJson($this->url($branch))->assertOk();
        $update = ['prefix' => 'ZZ', 'include_year' => true, 'number_width' => 6, 'reset_period' => 'yearly'];
        $this->postJson($this->url($branch), $this->body(['document_type' => 'refund']))->assertForbidden();
        $this->putJson($this->url($branch, "/{$policy->id}"), $update)->assertForbidden();
        $this->patchJson($this->url($branch, "/{$policy->id}/activate"))->assertForbidden();
        $this->patchJson($this->url($branch, "/{$policy->id}/archive"))->assertForbidden();
        $this->patchJson($this->url($branch, "/{$archived->id}/restore"))->assertForbidden();

        foreach ([
            [Permission::CREATE_DOCUMENT_NUMBERING_POLICIES, 'postJson', '', ['document_type' => 'refund']],
            [Permission::UPDATE_DOCUMENT_NUMBERING_POLICIES, 'patchJson', "/{$policy->id}/activate", []],
            [Permission::ARCHIVE_DOCUMENT_NUMBERING_POLICIES, 'patchJson', "/{$policy->id}/archive", []],
            [Permission::RESTORE_DOCUMENT_NUMBERING_POLICIES, 'patchJson', "/{$archived->id}/restore", []],
        ] as [$permission, $method, $suffix, $over]) {
            [$only] = $this->staff(41, [$permission], $branch);
            $this->actingAs($only);
            $this->{$method}($this->url($branch, $suffix), $method === 'postJson' ? $this->body($over) : [])->assertForbidden();
        }

        [$full] = $this->staff(41, null, $branch);
        $this->actingAs($full);
        $this->postJson($this->url($branch), $this->body(['document_type' => 'refund', 'prefix' => 'RF']))->assertRedirect();
        $this->patchJson($this->url($branch, "/{$archived->id}/restore"))->assertRedirect();
    }

    public function test_listing_searches_filters_sorts_and_pages(): void
    {
        [$user, $branch] = $this->staff(41);
        $sibling = $this->newBranch(41);
        $this->policy($branch, true, ['document_type' => 'invoice', 'prefix' => 'INV']);
        $this->policy($branch, false, ['document_type' => 'invoice', 'prefix' => 'BR-INV', 'is_active' => true]);
        $this->policy($branch, true, ['document_type' => 'receipt', 'prefix' => 'RCT', 'is_active' => true]);
        $this->policy($branch, true, ['document_type' => 'credit_note', 'prefix' => 'CN', 'include_year' => false, 'number_width' => 5, 'reset_period' => 'never']);
        $archived = $this->policy($branch, true, ['document_type' => 'quotation', 'prefix' => 'QUO']);
        DB::table('document_numbering_policies')->where('id', $archived->id)->update(['deleted_at' => now()->format('Y-m-d H:i:s')]);
        $this->policy($sibling, false, ['document_type' => 'payment', 'prefix' => 'SIB']);
        $this->actingAs($user);

        $list = fn (string $query = '') => $this->getJson($this->url($branch).($query === '' ? '' : '?'.$query))->assertOk()->json();
        $prefixes = fn (array $json) => array_column($json['data'], 'prefix');

        $this->assertSame(['CN', 'INV', 'BR-INV', 'RCT'], $prefixes($list()));
        $this->assertSame(['QUO'], $prefixes($list('status=archived')));
        $this->assertSame(['BR-INV', 'RCT'], $prefixes($list('status=active&sort=prefix')));
        $this->assertSame(['CN', 'INV'], $prefixes($list('status=inactive&sort=prefix')));
        $this->assertSame(['INV', 'BR-INV'], $prefixes($list('document_type=invoice&sort=scope&dir=asc')));
        $this->assertSame(['BR-INV'], $prefixes($list('scope=branch')));
        $this->assertSame(['CN', 'INV', 'RCT'], $prefixes($list('scope=clinic&sort=prefix')));
        $this->assertSame(['CN'], $prefixes($list('q=cn')));
        $this->assertSame([], $prefixes($list('q=%25')));
        $this->assertSame(['BR-INV', 'INV'], $prefixes($list('q=inv&sort=prefix')));
        $this->assertSame(['credit_note'], array_column($list('q=credit')['data'], 'document_type'));
        $this->assertSame(['RCT', 'INV', 'CN', 'BR-INV'], $prefixes($list('sort=prefix&dir=desc')));
        $page = $list('per_page=10&sort=prefix');
        $this->assertSame(4, $page['total']);
        $this->assertSame('INV-'.now()->year.'-000001', collect($page['data'])->firstWhere('prefix', 'INV')['example']);
        $this->assertSame('CN-00001', $list('q=cn')['data'][0]['example']);
        foreach (['per_page=7', 'status=gone', 'sort=id', 'dir=up', 'scope=other', 'document_type=voucher', 'page=0'] as $bad) {
            $this->getJson($this->url($branch).'?'.$bad)->assertStatus(422);
        }
    }

    public function test_issued_numbers_lock_the_format_and_archiving_but_not_switching_off(): void
    {
        [$user, $branch] = $this->staff(41);
        $this->actingAs($user);
        $policy = $this->policy($branch, false, ['is_active' => true]);
        $update = ['prefix' => 'NEW', 'include_year' => true, 'number_width' => 6, 'reset_period' => 'yearly'];

        $this->putJson($this->url($branch, "/{$policy->id}"), $update)->assertRedirect();
        $this->putJson($this->url($branch, "/{$policy->id}"), ['prefix' => 'OTHER'] + $update)->assertRedirect();

        $other = $this->policy($branch, false, ['document_type' => 'receipt', 'prefix' => 'RC', 'is_active' => true]);
        DocumentNumberSequence::factory()->forPolicy($other, '2026')->advancedTo(5)->create();
        $this->putJson($this->url($branch, "/{$policy->id}"), ['prefix' => 'AGAIN'] + $update)->assertRedirect();

        DocumentNumberSequence::factory()->forPolicy($policy, '2026')->advancedTo(12)->create();
        $this->putJson($this->url($branch, "/{$policy->id}"), ['prefix' => 'LATE'] + $update)->assertStatus(422)->assertJsonValidationErrors('prefix');
        $this->putJson($this->url($branch, "/{$policy->id}"), ['number_width' => 9] + $update)->assertStatus(422);
        $this->assertSame('AGAIN', $policy->fresh()->prefix);
        $this->putJson($this->url($branch, "/{$policy->id}"), ['prefix' => 'AGAIN'] + $update)->assertRedirect();

        $this->patchJson($this->url($branch, "/{$policy->id}/deactivate"))->assertRedirect();
        $this->patchJson($this->url($branch, "/{$policy->id}/archive"))->assertStatus(422)->assertJsonValidationErrors('policy');
        $this->assertNull($policy->fresh()->deleted_at);
        $this->patchJson($this->url($branch, "/{$policy->id}/activate"))->assertRedirect();
    }

    public function test_an_unexpected_counter_table_fails_closed(): void
    {
        [$user, $branch] = $this->staff(41);
        $this->actingAs($user);
        $policy = $this->policy($branch);
        DB::unprepared('DROP TABLE document_number_sequences');
        DB::unprepared('CREATE TABLE document_number_sequences (id INTEGER PRIMARY KEY, something_else INTEGER)');
        $update = ['prefix' => 'NEW', 'include_year' => true, 'number_width' => 6, 'reset_period' => 'yearly'];

        $this->putJson($this->url($branch, "/{$policy->id}"), $update)->assertStatus(422);
        $this->patchJson($this->url($branch, "/{$policy->id}/archive"))->assertStatus(422);
        $this->patchJson($this->url($branch, "/{$policy->id}/activate"))->assertRedirect();
        $this->assertSame('INV', $policy->fresh()->prefix);
    }

    public function test_restore_is_refused_when_the_scope_was_taken_meanwhile(): void
    {
        [$user, $branch] = $this->staff(41);
        $this->actingAs($user);
        $old = $this->policy($branch);
        $this->patchJson($this->url($branch, "/{$old->id}/archive"))->assertRedirect();
        $this->postJson($this->url($branch), $this->body(['prefix' => 'NEW']))->assertRedirect();

        $this->patchJson($this->url($branch, "/{$old->id}/restore"))->assertStatus(422)->assertJsonValidationErrors('policy');
        $this->assertNotNull($old->fresh()?->deleted_at ?? DocumentNumberingPolicy::withTrashed()->find($old->id)->deleted_at);
        $this->patchJson($this->url($branch, "/{$old->id}/archive"))->assertNotFound();
    }

    public function test_audit_failure_rolls_the_change_back(): void
    {
        [$user, $branch] = $this->staff(41);
        $this->actingAs($user);
        $policy = $this->policy($branch);
        DB::unprepared("CREATE TRIGGER fail_policy_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action LIKE 'document_numbering_policy.%' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");

        $this->withoutExceptionHandling();
        foreach ([
            fn () => $this->postJson($this->url($branch), $this->body(['document_type' => 'receipt'])),
            fn () => $this->patchJson($this->url($branch, "/{$policy->id}/activate")),
            fn () => $this->putJson($this->url($branch, "/{$policy->id}"), ['prefix' => 'ZZ', 'include_year' => true, 'number_width' => 6, 'reset_period' => 'yearly']),
            fn () => $this->patchJson($this->url($branch, "/{$policy->id}/archive")),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected audit failure.');
            } catch (\Throwable) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(1, DocumentNumberingPolicy::withTrashed()->count());
        $fresh = $policy->fresh();
        $this->assertSame(['INV', false, null], [$fresh->prefix, $fresh->is_active, $fresh->deleted_at]);
    }

    public function test_permissions_are_registered_and_default_deny_to_other_roles(): void
    {
        foreach (self::ALL as $code) {
            $this->assertContains($code, array_column(config('permissions.definitions'), 'code'));
        }
        $this->assertSame(1, collect(config('permissions.definitions'))->where('code', Permission::VIEW_DOCUMENT_NUMBERING_POLICIES)->where('sensitivity', 'low')->count());
        $this->assertSame(4, collect(config('permissions.definitions'))->whereIn('code', array_slice(self::ALL, 1))->where('sensitivity', 'high')->count());
    }

    public function test_the_screen_gets_its_props_and_the_sidebar_flag(): void
    {
        $main = $this->newBranch(41, true);
        $other = $this->newBranch(41);
        [$mainUser] = $this->staff(41, null, $main);
        [$branchUser] = $this->staff(41, null, $other);
        [$viewer] = $this->staff(41, [Permission::VIEW_DOCUMENT_NUMBERING_POLICIES], $other);
        $this->policy($other, true);
        $this->policy($other, false, ['document_type' => 'receipt', 'prefix' => 'RC']);

        $this->actingAs($branchUser)->get($this->url($other))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('clinic/document-numbering-policies/index')->where('branch.id', $other->id)->has('policies.data', 2)
            ->where('base', $this->url($other))->where('types', ['invoice', 'receipt', 'credit_note', 'refund', 'payment', 'quotation'])
            ->where('resetPeriods', ['never', 'yearly'])->where('abilities.create', true)->where('abilities.restore', true)
            ->where('clinicWide.create', false)->where('clinicWide.update', false)->where('can.documentNumberingPoliciesView', true));

        $this->actingAs($mainUser)->get($this->url($main))->assertInertia(fn (Assert $page) => $page
            ->has('policies.data', 1)->where('clinicWide.create', true)->where('clinicWide.restore', true));

        $this->actingAs($viewer)->get($this->url($other))->assertInertia(fn (Assert $page) => $page
            ->where('abilities.create', false)->where('abilities.update', false)->where('clinicWide.update', false)
            ->where('can.documentNumberingPoliciesView', true));

        $nobody = User::factory()->create(['scope' => 'clinic']);
        $this->actingAs($nobody)->get($this->url($other))->assertForbidden();
    }
}
