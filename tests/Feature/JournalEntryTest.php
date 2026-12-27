<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\JournalEntry;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Finance\JournalEntrySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class JournalEntryTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const URL = '/clinic/50/journal-entries';

    private const CODES = ['clinic.journal_entries.view', 'clinic.journal_entries.create', 'clinic.journal_entries.update',
        'clinic.journal_entries.post', 'clinic.journal_entries.reverse'];

    private User $actor;

    private int $entity;

    private int $branch;

    private int $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->grant('clinic_admin', ...self::CODES);
        $this->actingAs($this->actor);
        $main = DB::table('clinic_branches')->where('clinic_id', 50)->first();
        $this->branch = (int) $main->id;
        $this->entity = (int) $main->legal_entity_id;
        $this->second = $this->branch(50, 'TWO', $this->entity);
        $this->member($this->actor, $this->second, 'clinic_admin');
    }

    private function grant(string $role, string ...$codes): void
    {
        $id = DB::table('roles')->where(['scope' => 'clinic', 'code' => $role])->value('id');
        foreach ($codes as $code) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $id, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        }
    }

    private function branch(int $clinic, string $code, int $entity): int
    {
        return DB::table('clinic_branches')->insertGetId([
            'clinic_id' => $clinic, 'code' => $code, 'name' => $code, 'status' => 'active', 'time_zone' => 'Asia/Kabul',
            'is_main_branch' => false, 'country_iso2' => 'AF', 'currency_code' => 'AFN', 'default_locale_code' => 'en', 'legal_entity_id' => $entity,
        ]);
    }

    private function entity(int $clinic, string $number): int
    {
        return DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => $clinic, 'country_code' => 'AF', 'legal_name' => 'Entity '.$number, 'registration_number' => $number,
            'registration_status' => 'registered', 'registered_at' => '2020-01-01', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function member(User $user, int $branch, string $roleCode): void
    {
        $membership = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => 50, 'branch_id' => $branch, 'user_id' => $user->id,
            'status' => 'active', 'starts_at' => now()->utc()->subDay()->format('Y-m-d H:i:s')]);
        DB::table('user_branch_roles')->insert(['membership_id' => $membership, 'assigned_by' => $this->actor->id,
            'role_id' => DB::table('roles')->where(['scope' => 'clinic', 'code' => $roleCode])->value('id')]);
    }

    /** A user with a role at one branch only, who is not a clinic administrator. */
    private function branchUser(int $branch, string ...$codes): User
    {
        $user = User::factory()->create(['scope' => 'clinic', 'is_active' => true]);
        DB::table('roles')->insert(['code' => 'je_'.$user->id, 'name' => 'Journal '.$user->id, 'scope' => 'clinic', 'clinic_id' => 50, 'is_system' => false]);
        $this->member($user, $branch, 'je_'.$user->id);
        $this->grant('je_'.$user->id, ...$codes);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function input(array $overrides = []): array
    {
        return $overrides + ['legal_entity_id' => $this->entity, 'branch_id' => $this->branch, 'accounting_date' => '2026-01-15',
            'currency_code' => 'AFN', 'description' => 'Opening entry'];
    }

    /** @param array<string, mixed> $overrides */
    private function entry(array $overrides = []): JournalEntry
    {
        return JournalEntry::factory()->create($overrides + ['clinic_id' => 50, 'legal_entity_id' => $this->entity,
            'branch_id' => $this->branch, 'created_by' => $this->actor->id]);
    }

    public function test_create_numbers_the_draft_and_update_is_audited(): void
    {
        $this->post(self::URL, $this->input())->assertSessionHasNoErrors();
        $this->post(self::URL, $this->input(['branch_id' => null, 'description' => '  ']))->assertSessionHasNoErrors();
        $this->assertSame(['JE-000001', 'JE-000002'], JournalEntry::query()->orderBy('id')->pluck('journal_no')->all());
        $first = JournalEntry::query()->orderBy('id')->firstOrFail();
        $this->assertSame(['manual', 'draft', $this->actor->id, null], [$first->source_module, $first->status->value, $first->created_by, $first->posted_by]);
        $url = self::URL.'/'.$first->id;
        $this->put($url, $this->input(['accounting_date' => '2026-02-01', 'description' => 'Corrected']))->assertSessionHasNoErrors();
        // Saving the same values again writes nothing.
        $this->put($url, $this->input(['accounting_date' => '2026-02-01', 'description' => 'Corrected']))->assertSessionHasNoErrors();

        $logs = AuditLog::query()->where('entity_type', 'journal_entry')->get();
        $this->assertCount(3, $logs);
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'description', 'old_value' => 'Opening entry', 'new_value' => 'Corrected']);
    }

    public function test_values_and_links_are_validated_and_refusals_audited(): void
    {
        $this->post(self::URL, [])->assertSessionHasErrors(['legal_entity_id', 'accounting_date', 'currency_code']);
        foreach ([['accounting_date' => '2026-02-30'], ['journal_no' => 'X'], ['status' => 'posted'], ['clinic_id' => 51], ['reversal_of_id' => 1],
            ['description' => str_repeat('a', 1001)]] as $bad) {
            $this->post(self::URL, $this->input($bad))->assertSessionHasErrors(array_key_first($bad));
        }
        $other = $this->entity(50, 'SECOND');
        $this->post(self::URL, $this->input(['legal_entity_id' => $other]))->assertSessionHasErrors('branch_id');
        DB::table('currencies')->insertOrIgnore(['code' => 'USD', 'english_name' => 'Dollar', 'minor_units' => 2, 'is_active' => false]);
        $this->post(self::URL, $this->input(['currency_code' => 'USD']))->assertSessionHasErrors('currency_code');
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.journal_entry_create_refused', 'result' => 'failure']);
    }

    public function test_void_and_invalid_moves(): void
    {
        $entry = $this->entry();
        $url = self::URL.'/'.$entry->id;
        $this->post("$url/post")->assertSessionHasErrors(['entry' => 'An entry needs at least two lines before it is posted.']);
        $this->post("$url/reverse")->assertSessionHasErrors(['reason', 'accounting_date']);
        $this->post("$url/reverse", ['reason' => 'No', 'accounting_date' => '2026-01-15'])->assertSessionHasErrors('entry');
        $this->post("$url/void")->assertSessionHasErrors('reason');
        $this->post("$url/void", ['reason' => 'Entered twice'])->assertSessionHasNoErrors();
        $this->assertSame('reversed', $entry->fresh()->status->value);
        $this->put($url, $this->input())->assertSessionHasErrors('entry');
        $this->post("$url/void", ['reason' => 'Again'])->assertSessionHasErrors('entry');
        $this->post("$url/post")->assertSessionHasErrors('entry');
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'reason', 'new_value' => 'Entered twice']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.journal_entry_post_refused', 'result' => 'failure']);
        $this->delete($url)->assertStatus(405);
    }

    public function test_a_branch_user_sees_and_changes_only_that_branch(): void
    {
        $mine = $this->entry(['description' => 'Mine']);
        $theirs = $this->entry(['branch_id' => $this->second]);
        $none = $this->entry(['branch_id' => null]);
        $this->actingAs($this->branchUser($this->branch, ...self::CODES));

        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('entries.total', 1)->where('entries.data.0.description', 'Mine')
            ->has('branches', 1)->where('access.viewWhole', false));
        $this->get(self::URL.'?branch='.$this->second)->assertInertia(fn (Assert $page) => $page->where('entries.total', 0));
        $this->get(self::URL.'?branch=none')->assertInertia(fn (Assert $page) => $page->where('entries.total', 0));
        foreach ([$theirs, $none] as $foreign) {
            $url = self::URL.'/'.$foreign->id;
            $this->put($url, $this->input())->assertForbidden();
            $this->post("$url/void", ['reason' => 'No'])->assertForbidden();
            $this->post("$url/post")->assertForbidden();
            $this->post("$url/reverse", ['reason' => 'No', 'accounting_date' => '2026-01-15'])->assertForbidden();
        }
        $this->post(self::URL, $this->input(['branch_id' => $this->second]))->assertForbidden();
        $this->post(self::URL, $this->input(['branch_id' => null]))->assertForbidden();
        $this->put(self::URL.'/'.$mine->id, $this->input(['branch_id' => null]))->assertForbidden();
        $this->post(self::URL, $this->input())->assertSessionHasNoErrors();
    }

    public function test_permissions_default_to_deny(): void
    {
        $url = self::URL.'/'.$this->entry()->id;
        $this->actingAs($this->branchUser($this->branch))->get(self::URL)->assertForbidden()
            ->assertInertia(fn (Assert $page) => $page->component('errors/forbidden')->missing('entries'));
        $this->post(self::URL, $this->input())->assertForbidden();
        $this->actingAs($this->branchUser($this->branch, self::CODES[0]))->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('entries.data.0.can_update', false)->where('entries.data.0.can_post', false)->where('entries.data.0.can_reverse', false));
        $this->post(self::URL, $this->input())->assertForbidden();
        $this->put($url, $this->input())->assertForbidden();
        $this->post("$url/void", ['reason' => 'No'])->assertForbidden();
        $this->post("$url/post")->assertForbidden();
    }

    public function test_another_clinic_records_cannot_be_linked_read_or_changed(): void
    {
        $this->ensureClinic(51);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        $entity = $this->entity(51, 'FOREIGN');
        $branch = $this->branch(51, 'OTHER', $entity);
        $foreign = $this->entry(['clinic_id' => 51, 'legal_entity_id' => $entity, 'branch_id' => $branch]);

        $this->post(self::URL, $this->input(['legal_entity_id' => $entity]))->assertSessionHasErrors('legal_entity_id');
        $this->post(self::URL, $this->input(['branch_id' => $branch]))->assertSessionHasErrors('branch_id');
        $this->put(self::URL.'/'.$foreign->id, $this->input())->assertNotFound();
        $this->post(self::URL.'/'.$foreign->id.'/void', ['reason' => 'No'])->assertNotFound();
        $this->get('/clinic/51/journal-entries')->assertForbidden();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('entries.total', 0)->has('entities', 1));
    }

    public function test_list_search_filter_sort_and_pagination(): void
    {
        foreach (range(1, 20) as $number) {
            $this->entry(['journal_no' => sprintf('JE-%06d', $number), 'accounting_date' => sprintf('2026-03-%02d', $number)]);
        }
        $this->entry(['journal_no' => 'JE-000021', 'accounting_date' => '2026-01-01', 'description' => 'Rent 100%']);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->component('clinic/journal-entries/index')
            ->where('entries.total', 21)->has('entries.data', 20)->where('entries.data.0.journal_no', 'JE-000020'));
        $this->get(self::URL.'?page=2')->assertInertia(fn (Assert $page) => $page->has('entries.data', 1));
        $this->get(self::URL.'?sort=journal_no&dir=asc')->assertInertia(fn (Assert $page) => $page->where('entries.data.0.journal_no', 'JE-000001'));
        $this->get(self::URL.'?q=je-000007')->assertInertia(fn (Assert $page) => $page->where('entries.total', 1));
        $this->get(self::URL.'?q=%25')->assertInertia(fn (Assert $page) => $page->where('entries.total', 1));
        $this->get(self::URL.'?status=posted')->assertInertia(fn (Assert $page) => $page->where('entries.total', 0));
        $this->get(self::URL.'?entity=999')->assertInertia(fn (Assert $page) => $page->where('entries.total', 0));
    }

    public function test_database_guards_reject_invalid_rows(): void
    {
        $columns = array_column(DB::select('PRAGMA table_info(journal_entries)'), 'name');
        $this->assertSame(['id', 'clinic_id', 'legal_entity_id', 'branch_id', 'journal_no', 'accounting_date', 'currency_code', 'description',
            'source_module', 'source_event_key', 'status', 'created_by', 'posted_by', 'posted_at', 'created_at', 'reversal_of_id'], $columns);
        $id = $this->entry(['journal_no' => 'JE-000001', 'source_event_key' => 'one'])->id;
        $row = (array) DB::table('journal_entries')->where('id', $id)->first();
        unset($row['id']);
        $new = ['journal_no' => 'JE-000002', 'source_event_key' => 'two'] + $row;
        $table = fn () => DB::table('journal_entries')->where('id', $id);
        $posted = ['status' => 'posted', 'posted_by' => $this->actor->id, 'posted_at' => now()];
        $rejected = function (callable ...$writes): void {
            foreach ($writes as $write) {
                try {
                    $write();
                    $this->fail('The database accepted an invalid journal write.');
                } catch (QueryException) {
                    $this->assertDatabaseCount('journal_entries', 1);
                }
            }
        };
        $rejected(
            fn () => DB::table('journal_entries')->insert(['source_event_key' => 'two'] + $row),
            fn () => DB::table('journal_entries')->insert(['journal_no' => 'JE-000002'] + $row),
            fn () => DB::table('journal_entries')->insertOrIgnore(['id' => $id] + $new),
            fn () => DB::table('journal_entries')->insert($posted + $new),
            fn () => DB::table('journal_entries')->insert(['status' => 'void'] + $new),
            fn () => DB::table('journal_entries')->insert(['accounting_date' => '2026-02-30'] + $new),
            fn () => DB::table('journal_entries')->insert(['legal_entity_id' => 999999] + $new),
            fn () => DB::table('journal_entries')->insert(['legal_entity_id' => $this->entity(50, 'SECOND')] + $new),
            fn () => $table()->update(['journal_no' => 'JE-000009']),
            fn () => $table()->update(['created_by' => null]),
            fn () => $table()->update($posted),
            fn () => $table()->delete(),
        );
        $this->assertSame(1, $table()->update(['status' => 'reversed']));
        $rejected(fn () => $table()->update(['status' => 'draft']), fn () => $table()->update(['description' => 'Late']));
    }

    public function test_demo_seeder_is_idempotent(): void
    {
        $this->seed(JournalEntrySeeder::class);
        $this->seed(JournalEntrySeeder::class);
        $this->assertDatabaseCount('journal_entries', 1);
    }
}
