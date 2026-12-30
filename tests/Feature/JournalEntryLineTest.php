<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\ChartOfAccount;
use App\Models\Finance\FinancialAccount;
use App\Models\Finance\JournalEntry;
use App\Models\Finance\JournalEntryLine;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Finance\JournalEntryLineSeeder;
use Database\Seeders\Finance\JournalEntrySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class JournalEntryLineTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const URL = '/clinic/50/journal-entries';

    private const CODES = ['clinic.journal_entries.view', 'clinic.journal_entries.create', 'clinic.journal_entries.update',
        'clinic.journal_entries.post', 'clinic.journal_entries.reverse', 'clinic.journal_entry_lines.view',
        'clinic.journal_entry_lines.create', 'clinic.journal_entry_lines.update'];

    private User $actor;

    private int $entity;

    private int $branch;

    private int $second;

    private int $cash;

    private int $capital;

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
        $this->cash = $this->account(['code' => '1000', 'name' => 'Cash box']);
        $this->capital = $this->account(['code' => '3000', 'name' => 'Capital', 'account_class' => 'equity', 'normal_balance' => 'credit']);
        DB::table('accounting_periods')->insert(['clinic_id' => 50, 'legal_entity_id' => $this->entity, 'starts_on' => '2026-01-01',
            'ends_on' => '2026-12-31', 'status' => 'open']);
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

    private function member(User $user, int $branch, string $roleCode): void
    {
        $membership = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => 50, 'branch_id' => $branch, 'user_id' => $user->id,
            'status' => 'active', 'starts_at' => now()->utc()->subDay()->format('Y-m-d H:i:s')]);
        DB::table('user_branch_roles')->insert(['membership_id' => $membership, 'assigned_by' => $this->actor->id,
            'role_id' => DB::table('roles')->where(['scope' => 'clinic', 'code' => $roleCode])->value('id')]);
    }

    private function branchUser(int $branch, string ...$codes): User
    {
        $user = User::factory()->create(['scope' => 'clinic', 'is_active' => true]);
        DB::table('roles')->insert(['code' => 'jl_'.$user->id, 'name' => 'Lines '.$user->id, 'scope' => 'clinic', 'clinic_id' => 50, 'is_system' => false]);
        $this->member($user, $branch, 'jl_'.$user->id);
        $this->grant('jl_'.$user->id, ...$codes);

        return $user;
    }

    private function secondAdministrator(): User
    {
        $user = User::factory()->create(['scope' => 'clinic', 'is_active' => true]);
        $this->member($user, $this->branch, 'clinic_admin');

        return $user;
    }

    /** @param array<string, mixed> $overrides */
    private function account(array $overrides = []): int
    {
        return (int) ChartOfAccount::factory()->create($overrides + ['clinic_id' => 50])->id;
    }

    /** @param array<string, mixed> $overrides */
    private function money(array $overrides = []): int
    {
        return (int) FinancialAccount::factory()->create($overrides + ['clinic_id' => 50, 'legal_entity_id' => $this->entity,
            'branch_id' => null, 'created_by' => $this->actor->id])->id;
    }

    /** @param array<string, mixed> $overrides */
    private function entry(array $overrides = []): JournalEntry
    {
        return JournalEntry::factory()->create($overrides + ['clinic_id' => 50, 'legal_entity_id' => $this->entity,
            'branch_id' => $this->branch, 'created_by' => $this->actor->id]);
    }

    private function url(JournalEntry $entry): string
    {
        return self::URL.'/'.$entry->id.'/lines';
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function input(array $overrides = []): array
    {
        return $overrides + ['account_id' => $this->cash, 'debit' => '100', 'credit' => null, 'description' => 'Cash received'];
    }

    private function add(JournalEntry $entry, string $debit, string $credit): void
    {
        $this->post($this->url($entry), $this->input(['account_id' => $debit === '0' ? $this->capital : $this->cash,
            'debit' => $debit, 'credit' => $credit]))->assertSessionHasNoErrors();
    }

    private function balanced(): JournalEntry
    {
        $entry = $this->entry();
        $this->add($entry, '100', '0');
        $this->add($entry, '0', '100');

        return $entry;
    }

    public function test_create_update_and_removal_are_audited(): void
    {
        $entry = $this->entry();
        $this->post($this->url($entry), $this->input())->assertSessionHasNoErrors();
        $line = JournalEntryLine::query()->firstOrFail();
        $this->assertSame([$this->branch, '100.0000', '0.0000'], [$line->branch_id, $line->debit, $line->credit]);
        $url = $this->url($entry).'/'.$line->id;
        $this->put($url, $this->input(['debit' => '250.50']))->assertSessionHasNoErrors();
        // Saving the same values again writes nothing.
        $this->put($url, $this->input(['debit' => '250.5000']))->assertSessionHasNoErrors();
        $this->delete($url)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('journal_entry_lines', 0);

        $logs = AuditLog::query()->where('entity_type', 'journal_entry_line')->orderBy('id')->get();
        $this->assertSame(['clinic.journal_entry_line_created', 'clinic.journal_entry_line_updated', 'clinic.journal_entry_line_removed'],
            $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $this->assertDatabaseHas('audit_log_changes', ['audit_log_id' => $logs[1]->id, 'field' => 'debit', 'old_value' => '100.0000', 'new_value' => '250.5000']);
        $this->assertDatabaseHas('audit_log_changes', ['audit_log_id' => $logs[2]->id, 'field' => 'debit', 'old_value' => '250.5000', 'new_value' => null]);
    }

    public function test_invalid_lines_are_refused_and_rounding_follows_the_currency(): void
    {
        $entry = $this->entry();
        $url = $this->url($entry);
        $parent = $this->account(['code' => '2000']);
        $this->account(['code' => '2001', 'parent_id' => $parent]);
        foreach ([
            'debit' => ['credit' => '5'], 'account_id' => ['account_id' => $parent], 'branch_id' => ['branch_id' => $this->second],
        ] as $field => $bad) {
            $this->post($url, $this->input($bad))->assertSessionHasErrors($field);
        }
        foreach ([['debit' => null], ['debit' => '0'], ['debit' => '-5'], ['debit' => '1e3'], ['debit' => '100000000000'], ['debit' => '1.005']] as $bad) {
            $this->post($url, $this->input($bad))->assertSessionHasErrors('debit');
        }
        $this->post($url, $this->input(['account_id' => $this->account(['is_active' => false])]))->assertSessionHasErrors('account_id');
        $this->post($url, $this->input(['journal_entry_id' => 1]))->assertSessionHasErrors('journal_entry_id');
        $this->post($url, $this->input(['clinic_id' => 51]))->assertSessionHasErrors('clinic_id');
        $this->assertDatabaseCount('journal_entry_lines', 0);
        $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.journal_entry_line_create_refused', 'result' => 'failure']);

        foreach ([['JPY', 0, '1.5', '2'], ['KWD', 3, '1.2345', '1.234']] as [$code, $units, $bad, $good]) {
            DB::table('currencies')->insert(['code' => $code, 'english_name' => $code, 'minor_units' => $units, 'is_active' => true]);
            $other = $this->entry(['currency_code' => $code]);
            $this->post($this->url($other), $this->input(['debit' => $bad]))->assertSessionHasErrors('debit');
            $this->post($this->url($other), $this->input(['debit' => $good]))->assertSessionHasNoErrors();
        }
    }

    public function test_financial_account_must_match_entity_currency_and_branch(): void
    {
        DB::table('currencies')->insert(['code' => 'USD', 'english_name' => 'Dollar', 'minor_units' => 2, 'is_active' => true]);
        $url = $this->url($this->entry());
        foreach ([['currency_code' => 'USD'], ['branch_id' => $this->second], ['is_active' => false]] as $bad) {
            $this->post($url, $this->input(['financial_account_id' => $this->money($bad)]))->assertSessionHasErrors('financial_account_id');
        }
        $this->post($url, $this->input(['financial_account_id' => $this->money()]))->assertSessionHasNoErrors();
        $this->post($url, $this->input(['financial_account_id' => $this->money(['branch_id' => $this->branch])]))->assertSessionHasNoErrors();
    }

    public function test_another_clinic_records_cannot_be_linked_read_or_changed(): void
    {
        $this->ensureClinic(51);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        $entity = DB::table('clinic_legal_entities')->insertGetId(['clinic_id' => 51, 'country_code' => 'AF', 'legal_name' => 'Foreign',
            'registration_number' => 'FOREIGN', 'registration_status' => 'registered', 'registered_at' => '2020-01-01', 'created_at' => now(), 'updated_at' => now()]);
        $branch = $this->branch(51, 'OTHER', $entity);
        $account = $this->account(['clinic_id' => 51]);
        $money = $this->money(['clinic_id' => 51, 'legal_entity_id' => $entity]);
        $foreign = $this->entry(['clinic_id' => 51, 'legal_entity_id' => $entity, 'branch_id' => $branch]);
        $foreignLine = JournalEntryLine::factory()->create(['clinic_id' => 51, 'journal_entry_id' => $foreign->id, 'account_id' => $account, 'branch_id' => $branch]);

        $mine = $this->entry(['branch_id' => null]);
        $this->post($this->url($mine), $this->input(['account_id' => $account]))->assertSessionHasErrors('account_id');
        $this->post($this->url($mine), $this->input(['financial_account_id' => $money]))->assertSessionHasErrors('financial_account_id');
        $this->post($this->url($mine), $this->input(['branch_id' => $branch]))->assertSessionHasErrors('branch_id');
        $this->get($this->url($foreign))->assertNotFound();
        $this->post($this->url($foreign), $this->input())->assertNotFound();
        $this->put($this->url($foreign).'/'.$foreignLine->id, $this->input())->assertNotFound();
        $this->delete($this->url($mine).'/'.$foreignLine->id)->assertNotFound();
        $this->get('/clinic/51/journal-entries/'.$foreign->id.'/lines')->assertForbidden();
        $this->assertDatabaseCount('journal_entry_lines', 1);
    }

    public function test_posting_needs_balance_two_lines_and_an_open_period(): void
    {
        $entry = $this->entry();
        $post = self::URL.'/'.$entry->id.'/post';
        $this->add($entry, '100', '0');
        $this->post($post)->assertSessionHasErrors(['entry' => 'An entry needs at least two lines before it is posted.']);
        $this->add($entry, '0', '99.99');
        $this->post($post)->assertSessionHasErrors(['entry' => 'Total debit must equal total credit.']);
        $this->add($entry, '0', '0.01');
        DB::table('accounting_periods')->update(['status' => 'closing']);
        $this->post($post)->assertSessionHasErrors(['entry' => 'No open accounting period of the legal entity covers this date.']);
        DB::table('accounting_periods')->update(['status' => 'open']);
        $this->post($post)->assertSessionHasNoErrors();
        $this->assertSame(['posted', $this->actor->id], [$entry->fresh()->status->value, $entry->fresh()->posted_by]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.journal_entry_posted']);

        $line = JournalEntryLine::query()->firstOrFail();
        $this->post($this->url($entry), $this->input())->assertSessionHasErrors('entry');
        $this->put($this->url($entry).'/'.$line->id, $this->input(['debit' => '1']))->assertSessionHasErrors('entry');
        $this->delete($this->url($entry).'/'.$line->id)->assertSessionHasErrors('entry');
        $this->assertDatabaseCount('journal_entry_lines', 3);
    }

    public function test_amounts_that_binary_fractions_miss_still_balance(): void
    {
        $entry = $this->entry();
        $this->add($entry, '0.1', '0');
        $this->add($entry, '0.2', '0');
        $this->add($entry, '0', '0.3');
        $this->get($this->url($entry))->assertInertia(fn (Assert $page) => $page->where('totals.debit', '0.3000')->where('totals.difference', '0.0000'));
        $this->post(self::URL.'/'.$entry->id.'/post')->assertSessionHasNoErrors();
    }

    public function test_the_creator_cannot_post_when_another_administrator_exists(): void
    {
        $entry = $this->balanced();
        $other = $this->secondAdministrator();
        $this->post(self::URL.'/'.$entry->id.'/post')->assertSessionHasErrors(['entry' => 'Another administrator must post an entry you created.']);
        $this->actingAs($other)->post(self::URL.'/'.$entry->id.'/post')->assertSessionHasNoErrors();
        $this->assertSame($other->id, $entry->fresh()->posted_by);
    }

    public function test_reversal_mirrors_the_lines_and_links_to_the_original(): void
    {
        $entry = $this->balanced();
        $reverse = self::URL.'/'.$entry->id.'/reverse';
        $this->post(self::URL.'/'.$entry->id.'/post')->assertSessionHasNoErrors();
        // A retired account does not stop the history being mirrored.
        DB::table('chart_of_accounts')->where('id', $this->cash)->update(['is_active' => false]);
        $this->post($reverse, ['reason' => 'Wrong', 'accounting_date' => '2027-01-01'])->assertSessionHasErrors('accounting_date');
        $this->assertDatabaseCount('journal_entries', 1);
        $this->post($reverse, ['reason' => 'Wrong amount', 'accounting_date' => '2026-02-01'])->assertSessionHasNoErrors();

        $mirror = JournalEntry::query()->where('reversal_of_id', $entry->id)->firstOrFail();
        $this->assertSame(['posted', 'reversal', '2026-02-01', 'Wrong amount'], [$mirror->status->value, $mirror->source_module, $mirror->accounting_date, $mirror->description]);
        $this->assertSame('reversed', $entry->fresh()->status->value);
        $this->assertSame([[$this->cash, '0.0000', '100.0000'], [$this->capital, '100.0000', '0.0000']],
            JournalEntryLine::query()->where('journal_entry_id', $mirror->id)->orderBy('id')->get()
                ->map(fn (JournalEntryLine $line): array => [$line->account_id, $line->debit, $line->credit])->all());
        $this->post($reverse, ['reason' => 'Again', 'accounting_date' => '2026-02-01'])->assertSessionHasErrors('entry');
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'reason', 'new_value' => 'Wrong amount']);
    }

    public function test_a_header_change_must_still_fit_the_lines(): void
    {
        $entry = $this->balanced();
        $header = ['legal_entity_id' => $this->entity, 'branch_id' => $this->second, 'accounting_date' => '2026-01-15', 'currency_code' => 'AFN'];
        $this->put(self::URL.'/'.$entry->id, $header)->assertSessionHasErrors('entry');
        // Lines that name a branch still fit an entry without one.
        $this->put(self::URL.'/'.$entry->id, ['branch_id' => null] + $header)->assertSessionHasNoErrors();
        DB::table('currencies')->insert(['code' => 'USD', 'english_name' => 'Dollar', 'minor_units' => 2, 'is_active' => true]);
        $this->put(self::URL.'/'.$entry->id, ['branch_id' => null, 'currency_code' => 'USD'] + $header)->assertSessionHasNoErrors();
    }

    public function test_permissions_default_to_deny_and_branches_are_limited(): void
    {
        $entry = $this->balanced();
        $line = JournalEntryLine::query()->firstOrFail();
        $theirs = $this->entry(['branch_id' => $this->second]);
        $none = $this->entry(['branch_id' => null]);
        $url = $this->url($entry);

        // Viewing entries does not by itself show their lines.
        $this->actingAs($this->branchUser($this->branch, 'clinic.journal_entries.view'))->get($url)->assertForbidden()
            ->assertInertia(fn (Assert $page) => $page->component('errors/forbidden')->missing('lines'));
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('entries.data.0.can_lines', false));

        $this->actingAs($this->branchUser($this->branch, 'clinic.journal_entries.view', 'clinic.journal_entry_lines.view'));
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('can.create', false)->where('can.update', false)->where('can.post', false)->has('branches', 1));
        $this->post($url, $this->input())->assertForbidden();
        $this->put($url.'/'.$line->id, $this->input())->assertForbidden();
        $this->delete($url.'/'.$line->id)->assertForbidden();

        $this->actingAs($this->branchUser($this->branch, ...self::CODES));
        $this->post($url, $this->input())->assertSessionHasNoErrors();
        foreach ([$theirs, $none] as $hidden) {
            $this->get($this->url($hidden))->assertForbidden();
            $this->post($this->url($hidden), $this->input())->assertForbidden();
        }
    }

    public function test_account_choices_are_scoped_before_sending_the_page(): void
    {
        $shared = $this->money(['code' => 'A-SHARED']);
        $mine = $this->money(['code' => 'B-MAIN', 'branch_id' => $this->branch]);
        $hidden = $this->money(['code' => 'C-OTHER', 'branch_id' => $this->second]);
        $entry = $this->entry();
        $this->actingAs($this->branchUser($this->branch, ...self::CODES));
        $this->get($this->url($entry))->assertInertia(fn (Assert $page) => $page
            ->has('financialAccounts', 2)->where('financialAccounts.0.id', $shared)
            ->where('financialAccounts.1.id', $mine)->has('branches', 1));
        $this->post($this->url($entry), $this->input(['financial_account_id' => $hidden]))
            ->assertSessionHasErrors('financial_account_id');
    }

    public function test_branchless_entries_do_not_bypass_branch_permissions(): void
    {
        $entry = $this->entry(['branch_id' => null]);
        $url = $this->url($entry);
        $this->money(['branch_id' => $this->second]);
        $limited = $this->secondAdministrator();
        $this->actingAs($limited)->get($url)->assertInertia(fn (Assert $page) => $page
            ->has('branches', 1)->where('branches.0.id', $this->branch)->has('financialAccounts', 0));
        $this->post($url, $this->input(['branch_id' => $this->second]))->assertForbidden();
        $this->post($url, $this->input(['branch_id' => $this->branch]))->assertSessionHasNoErrors();
        $line = JournalEntryLine::query()->sole();
        $this->put($url.'/'.$line->id, $this->input(['branch_id' => $this->second]))->assertForbidden();
        $this->actingAs($this->actor)->post($url, $this->input([
            'branch_id' => $this->second, 'debit' => '0', 'credit' => '100', 'account_id' => $this->capital,
        ]))->assertSessionHasNoErrors();
        $this->actingAs($limited)->get($url)->assertForbidden();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('entries.total', 0));
        $this->delete($url.'/'.$line->id)->assertForbidden();
        $this->post(self::URL.'/'.$entry->id.'/post')->assertForbidden();
        $this->assertDatabaseCount('journal_entry_lines', 2);
        $this->actingAs($this->actor)->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('entries.total', 1)->where('entries.data.0.can_lines', true));
    }

    public function test_search_and_pagination(): void
    {
        $entry = $this->entry();
        foreach (range(1, 20) as $number) {
            $this->add($entry, '1', '0');
        }
        $this->add($entry, '0', '20');
        $url = $this->url($entry);
        $this->get($url)->assertInertia(fn (Assert $page) => $page->component('clinic/journal-entries/lines')
            ->where('lines.total', 21)->has('lines.data', 20)->has('accounts', 2)->where('totals.count', 21)->where('totals.difference', '0.0000'));
        $this->get($url.'?page=2')->assertInertia(fn (Assert $page) => $page->has('lines.data', 1));
        $this->get($url.'?q=capital')->assertInertia(fn (Assert $page) => $page->where('lines.total', 1)->where('totals.count', 21));
        $this->get($url.'?q=%25')->assertInertia(fn (Assert $page) => $page->where('lines.total', 0));
    }

    public function test_database_guards_reject_invalid_writes(): void
    {
        $this->assertSame(['id', 'clinic_id', 'journal_entry_id', 'account_id', 'financial_account_id', 'branch_id', 'debit', 'credit', 'description'],
            array_column(DB::select('PRAGMA table_info(journal_entry_lines)'), 'name'));
        $entry = $this->entry();
        $row = ['clinic_id' => 50, 'journal_entry_id' => $entry->id, 'account_id' => $this->cash, 'branch_id' => $this->branch, 'debit' => 10, 'credit' => 0];
        $lines = fn () => DB::table('journal_entry_lines');
        $header = fn () => DB::table('journal_entries')->where('id', $entry->id);
        $posted = ['status' => 'posted', 'posted_by' => $this->actor->id, 'posted_at' => now()];
        $rejected = function (callable ...$writes): void {
            foreach ($writes as $write) {
                try {
                    $write();
                    $this->fail('The database accepted an invalid journal write.');
                } catch (QueryException) {
                    $this->addToAssertionCount(1);
                }
            }
        };
        $rejected(
            fn () => $lines()->insert(['credit' => 10] + $row),
            fn () => $lines()->insert(['debit' => 0] + $row),
            fn () => $lines()->insert(['debit' => -1] + $row),
            fn () => $lines()->insert(['debit' => 'ten'] + $row),
            fn () => $lines()->insert(['debit' => 1.005] + $row),
            fn () => $lines()->insert(['branch_id' => $this->second] + $row),
            fn () => $lines()->insert(['account_id' => 999999] + $row),
        );
        $id = $lines()->insertGetId($row);
        $rejected(fn () => $header()->update($posted), fn () => $lines()->insertOrIgnore(['id' => $id] + $row),
            fn () => $lines()->where('id', $id)->update(['journal_entry_id' => $this->entry()->id]));
        $lines()->insert(['debit' => 0, 'credit' => 9] + $row);
        $rejected(fn () => $header()->update($posted));
        $lines()->insert(['debit' => 0, 'credit' => 1] + $row);
        $this->assertSame(1, $header()->update($posted));
        $rejected(
            fn () => $lines()->insert($row),
            fn () => $lines()->where('id', $id)->update(['debit' => 11]),
            fn () => $lines()->where('id', $id)->delete(),
            // Only a posted reversing entry may mark a posted one reversed.
            fn () => $header()->update(['status' => 'reversed']),
        );
    }

    public function test_accounts_with_posted_lines_keep_their_class(): void
    {
        $this->grant('clinic_admin', 'clinic.chart_of_accounts.view', 'clinic.chart_of_accounts.update');
        $entry = $this->balanced();
        $url = '/clinic/50/chart-of-accounts/'.$this->cash;
        $data = ['code' => '1000', 'name' => 'Cash box', 'account_class' => 'expense', 'normal_balance' => 'debit', 'is_active' => true];
        $this->put($url, $data)->assertSessionHasNoErrors();
        $this->put($url, ['account_class' => 'asset'] + $data)->assertSessionHasNoErrors();
        $this->post(self::URL.'/'.$entry->id.'/post')->assertSessionHasNoErrors();
        $this->put($url, $data)->assertSessionHasErrors('account_class');
        $this->put($url, ['account_class' => 'asset', 'normal_balance' => 'credit'] + $data)->assertSessionHasErrors('normal_balance');
        $this->put($url, ['account_class' => 'asset', 'name' => 'Main cash'] + $data)->assertSessionHasNoErrors();
    }

    public function test_demo_seeder_is_idempotent_and_balanced(): void
    {
        $this->seed([JournalEntrySeeder::class, JournalEntryLineSeeder::class, JournalEntryLineSeeder::class]);
        $this->assertDatabaseCount('journal_entry_lines', 2);
        $this->assertSame((float) JournalEntryLine::query()->sum('debit'), (float) JournalEntryLine::query()->sum('credit'));
    }
}
