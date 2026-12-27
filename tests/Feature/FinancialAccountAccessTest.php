<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\FinancialAccount;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class FinancialAccountAccessTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private const ALL = [Permission::VIEW_FINANCIAL_ACCOUNTS, Permission::CREATE_FINANCIAL_ACCOUNTS, Permission::UPDATE_FINANCIAL_ACCOUNTS,
        Permission::ARCHIVE_FINANCIAL_ACCOUNTS, Permission::RESTORE_FINANCIAL_ACCOUNTS, Permission::REVEAL_FINANCIAL_ACCOUNTS];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['AFN' => true, 'USD' => true, 'EUR' => false] as $code => $active) {
            DB::table('currencies')->updateOrInsert(['code' => $code], ['english_name' => $code, 'minor_units' => 2, 'is_active' => $active]);
        }
        DB::table('countries')->insertOrIgnore(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
    }

    private function entity(int $clinic, string $status = 'registered', string $tag = ''): int
    {
        return DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => $clinic, 'country_code' => 'AF', 'legal_name' => 'Operator '.$status.$clinic.$tag,
            'registration_status' => $status, 'registration_number' => 'R-'.$status.$clinic.$tag, 'registered_at' => '2020-01-01',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array<string, int> A clinic branch linked to a registered legal entity. */
    private function office(int $clinic): array
    {
        $f = $this->fixture($clinic, true);
        $f['entity'] = $this->entity($clinic);
        DB::table('clinic_branches')->where('id', $f['branch'])->update(['legal_entity_id' => $f['entity']]);

        return $f;
    }

    /**
     * @param  array<string, int>  $f
     * @return array<string, int> A further branch of the same clinic (the shared fixture makes one branch per clinic).
     */
    private function branch(array $f, string $code, ?int $entity): array
    {
        return ['branch' => DB::table('clinic_branches')->insertGetId(['clinic_id' => $f['clinic'], 'code' => $code, 'name' => 'Test',
            'status' => 'draft', 'legal_entity_id' => $entity])] + $f;
    }

    /**
     * @param  array<string, int>  $f
     * @param  list<string>  $permissions
     */
    private function staff(array $f, array $permissions = self::ALL): User
    {
        $user = User::factory()->create(['scope' => 'clinic']);
        $member = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'user_id' => $user->id,
            'starts_at' => now()->subDay()->utc()->toDateTimeString(), 'status' => 'active']);
        $role = DB::table('roles')->insertGetId(['code' => 'fa_'.$user->id, 'name' => 'Finance staff', 'scope' => 'clinic', 'clinic_id' => $f['clinic'], 'is_system' => false]);
        foreach ($permissions as $code) {
            $p = Permission::where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $p->id]);
        }
        DB::table('user_branch_roles')->insert(['membership_id' => $member, 'role_id' => $role, 'assigned_by' => $f['user']]);

        return $user;
    }

    /** @param array<string, int> $f */
    private function url(array $f, string $tail = ''): string
    {
        return "/clinics/{$f['clinic']}/branches/{$f['branch']}/financial-accounts".$tail;
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function input(array $override = []): array
    {
        return $override + ['scope' => 'branch', 'code' => 'CASH-1', 'account_name' => 'Front desk cash', 'account_type' => 'cash',
            'currency_code' => 'AFN', 'account_identifier' => 'TOPSECRET-IDENT-4321', 'is_default' => false, 'allow_negative' => false, 'is_active' => true];
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function changes(array $override = []): array
    {
        return $override + ['account_name' => 'Front desk cash', 'account_identifier' => null, 'is_default' => false, 'allow_negative' => false, 'is_active' => true];
    }

    private function id(string $code, int $clinic): int
    {
        return (int) FinancialAccount::withTrashed()->where(['clinic_id' => $clinic, 'code' => $code])->value('id');
    }

    private function auditDump(): string
    {
        return (string) json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get()]);
    }

    public function test_create_and_update_succeed_are_audited_and_never_expose_the_identifier(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);

        $this->actingAs($user)->postJson($this->url($f), $this->input(['code' => ' cash-1 ', 'is_default' => true]))->assertStatus(303);
        $account = FinancialAccount::findOrFail($this->id('CASH-1', 61));
        $this->assertSame($f['branch'], (int) $account->branch_id);
        $this->assertSame($f['entity'], (int) $account->legal_entity_id);
        $this->assertSame((int) $user->id, (int) $account->created_by);
        $this->assertSame('TOPSECRET-IDENT-4321', $account->account_identifier_encrypted);

        $this->actingAs($user)->putJson($this->url($f, "/{$account->id}"), $this->changes(['account_name' => 'Safe', 'account_identifier' => 'OTHERSECRET-9999', 'allow_negative' => true, 'is_default' => true]))
            ->assertStatus(303);
        $account->refresh();
        $this->assertSame('Safe', $account->account_name);
        $this->assertSame('OTHERSECRET-9999', $account->account_identifier_encrypted);
        $this->assertTrue($account->allow_negative);

        $this->actingAs($user)->putJson($this->url($f, "/{$account->id}"), $this->changes(['account_name' => 'Safe', 'allow_negative' => true, 'is_default' => true]))->assertStatus(303);
        $this->assertSame(1, AuditLog::where('action', 'financial_account.created')->count());
        $this->assertSame(1, AuditLog::where('action', 'financial_account.updated')->count());

        $list = $this->actingAs($user)->getJson($this->url($f))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringNotContainsString('SECRET', $list->baseResponse->getContent() ?: '');
        $this->assertStringNotContainsString('account_identifier', $list->baseResponse->getContent() ?: '');
        foreach (['SECRET', 'Safe', 'Front desk', 'eyJpdiI6'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $this->auditDump());
        }

        $page = $this->withoutVite()->actingAs($user)->get($this->url($f))->assertOk();
        $page->assertInertia(fn (AssertableInertia $inertia) => $inertia->component('clinic/financial-accounts/index', false)
            ->where('canOpen', true)->where('abilities.reveal', true)->where('can.financialAccountsView', true)
            ->where('financialAccountsUrl', $this->url($f))->where('paymentMethodsUrl', null)->has('accounts.data', 1));
        $this->assertStringNotContainsString('SECRET', $page->baseResponse->getContent() ?: '');
    }

    public function test_reveal_returns_only_a_masked_tail_and_is_audited(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        $this->actingAs($user)->postJson($this->url($f), $this->input())->assertStatus(303);
        $this->actingAs($user)->postJson($this->url($f), $this->input(['code' => 'SHORT', 'account_identifier' => '12345']))->assertStatus(303);

        $this->actingAs($user)->postJson($this->url($f, '/'.$this->id('CASH-1', 61).'/reveal'))->assertOk()
            ->assertExactJson(['masked' => '•••• 4321'])->assertHeader('Cache-Control', 'no-store, private');
        $this->actingAs($user)->postJson($this->url($f, '/'.$this->id('SHORT', 61).'/reveal'))->assertOk()->assertExactJson(['masked' => '••••']);
        $this->assertSame(2, AuditLog::where('action', 'financial_account.revealed')->count());
        $this->assertStringNotContainsString('4321', (string) json_encode(DB::table('audit_log_changes')->where('field', '!=', 'branch_id')->get(['new_value'])));
        $this->actingAs($user)->getJson($this->url($f, '/'.$this->id('CASH-1', 61).'/reveal'))->assertStatus(405);
    }

    public function test_bad_input_foreign_records_and_duplicate_codes_are_rejected(): void
    {
        $f = $this->office(61);
        $other = $this->office(62);
        $user = $this->staff($f);

        $foreign = ['legal_entity_id' => $other['entity'], 'branch_id' => $other['branch'], 'clinic_id' => $other['clinic'], 'created_by' => 1];
        foreach ($foreign as $field => $value) {
            $this->actingAs($user)->postJson($this->url($f), $this->input([$field => $value]))->assertStatus(422)->assertJsonValidationErrors('request');
        }
        $bad = [
            'scope' => ['', 'clinic'], 'code' => ['', 'A B', str_repeat('A', 41), '-A'], 'account_name' => ['', '  ', str_repeat('n', 181)],
            'account_type' => ['', 'crypto'], 'currency_code' => ['EUR', 'XXX', 'A'], 'account_identifier' => ['', '123', str_repeat('1', 191), "ab\ncd"],
            'is_default' => ['yes'], 'allow_negative' => [2], 'is_active' => [null],
        ];
        foreach ($bad as $field => $values) {
            foreach ($values as $value) {
                $this->actingAs($user)->postJson($this->url($f), $this->input([$field => $value]))->assertStatus(422)->assertJsonValidationErrors($field);
            }
        }
        $this->actingAs($user)->postJson($this->url($f), $this->input(['is_default' => true, 'is_active' => false]))->assertStatus(422)->assertJsonValidationErrors('is_default');
        $this->actingAs($user)->postJson($this->url($f).'?clinic_id=62', $this->input())->assertStatus(422);
        $this->assertSame(0, FinancialAccount::count());

        $this->actingAs($user)->postJson($this->url($f), $this->input())->assertStatus(303);
        $this->actingAs($user)->postJson($this->url($f), $this->input(['code' => 'cash-1', 'account_type' => 'bank']))->assertStatus(422)->assertJsonValidationErrors('code');
        $id = $this->id('CASH-1', 61);
        foreach (['code' => 'NEW', 'account_type' => 'bank', 'currency_code' => 'USD', 'scope' => 'entity', 'legal_entity_id' => $other['entity']] as $field => $value) {
            $this->actingAs($user)->putJson($this->url($f, "/$id"), $this->changes([$field => $value]))->assertStatus(422)->assertJsonValidationErrors('request');
        }
        $this->assertSame(1, FinancialAccount::count());

        $web = $this->actingAs($user)->from($this->url($f))->post($this->url($f), $this->input(['code' => 'bad code']));
        $web->assertRedirect()->assertSessionHasErrors('code');
        $this->assertArrayNotHasKey('account_identifier', session()->getOldInput());
    }

    public function test_only_one_default_per_scope_and_the_old_default_is_cleared_and_audited(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        $this->actingAs($user)->postJson($this->url($f), $this->input(['code' => 'A', 'is_default' => true]))->assertStatus(303);
        $this->actingAs($user)->postJson($this->url($f), $this->input(['code' => 'B', 'is_default' => true]))->assertStatus(303);
        $this->actingAs($user)->postJson($this->url($f), $this->input(['code' => 'C', 'is_default' => true, 'currency_code' => 'USD']))->assertStatus(303);
        $this->actingAs($user)->postJson($this->url($f), $this->input(['code' => 'D', 'is_default' => true, 'scope' => 'entity']))->assertStatus(303);
        $this->assertSame(['B', 'C', 'D'], FinancialAccount::where('is_default', true)->orderBy('code')->pluck('code')->all());
        $this->assertSame(1, AuditLog::where('action', 'financial_account.updated')->count());

        $this->actingAs($user)->putJson($this->url($f, '/'.$this->id('A', 61)), $this->changes(['is_default' => true]))->assertStatus(303);
        $this->assertSame(['A', 'C', 'D'], FinancialAccount::where('is_default', true)->orderBy('code')->pluck('code')->all());
    }

    public function test_entity_and_branch_rules(): void
    {
        $f = $this->office(61);
        $second = $this->branch($f, 'SECOND', $f['entity']);
        $elsewhere = $this->branch($f, 'THIRD', $this->entity(61, 'registered', 'b'));
        $unlinked = $this->branch($f, 'FOURTH', null);
        $draft = $this->branch($f, 'FIFTH', $this->entity(61, 'draft'));
        $user = $this->staff($f);

        $this->actingAs($user)->postJson($this->url($f), $this->input(['code' => 'MINE']))->assertStatus(303);
        $this->actingAs($user)->postJson($this->url($f), $this->input(['code' => 'SHARED', 'scope' => 'entity']))->assertStatus(303);
        $this->assertNull(FinancialAccount::where('code', 'SHARED')->value('branch_id'));

        $codes = fn (array $branch) => $this->actingAs($this->staff($branch))->getJson($this->url($branch))->assertOk()->json('data.*.code');
        $this->assertSame(['MINE', 'SHARED'], $codes($f));
        $this->assertSame(['SHARED'], $codes($second));
        $this->assertSame([], $codes($elsewhere));
        $this->assertSame([], $codes($unlinked));

        $peer = $this->staff($second);
        $mine = $this->id('MINE', 61);
        $this->actingAs($peer)->putJson($this->url($second, "/$mine"), $this->changes())->assertStatus(404);
        $this->actingAs($peer)->postJson($this->url($second, "/$mine/reveal"))->assertStatus(404);
        $this->actingAs($peer)->putJson($this->url($second, '/'.$this->id('SHARED', 61)), $this->changes(['account_name' => 'Head office']))->assertStatus(303);

        foreach ([$unlinked, $draft] as $branch) {
            $this->actingAs($this->staff($branch))->postJson($this->url($branch), $this->input(['code' => 'NEW']))->assertStatus(422)->assertJsonValidationErrors('scope');
        }
        DB::table('clinic_branches')->where('id', $f['branch'])->update(['status' => 'closed']);
        $this->actingAs($user)->postJson($this->url($f), $this->input(['code' => 'NEW']))->assertForbidden();
        $this->assertSame(2, FinancialAccount::count());
    }

    public function test_another_clinic_and_a_user_without_the_branch_are_denied(): void
    {
        $f = $this->office(61);
        $other = $this->office(62);
        $second = $this->branch($f, 'SECOND', $f['entity']);
        $user = $this->staff($f);
        $stranger = $this->staff($other);
        $this->actingAs($user)->postJson($this->url($f), $this->input())->assertStatus(303);
        $id = $this->id('CASH-1', 61);

        $this->getJson($this->url($f))->assertOk();
        foreach ([$this->url($f), $this->url($second)] as $url) {
            $this->actingAs($stranger)->getJson($url)->assertForbidden();
            $this->actingAs($stranger)->postJson($url, $this->input(['code' => 'X']))->assertForbidden();
        }
        $this->actingAs($user)->getJson($this->url($second))->assertForbidden();
        $this->actingAs($stranger)->putJson($this->url($other, "/$id"), $this->changes())->assertStatus(404);
        $this->actingAs($stranger)->postJson($this->url($other, "/$id/reveal"))->assertStatus(404);
        $this->actingAs($stranger)->patchJson($this->url($other, "/$id/archive"))->assertStatus(404);
        $this->assertSame('Front desk cash', FinancialAccount::findOrFail($id)->account_name);

        $this->actingAs($this->staff($f, []))->getJson($this->url($f))->assertForbidden();
        $this->withoutVite()->actingAs($this->staff($f, []))->get($this->url($f))->assertForbidden()
            ->assertInertia(fn (AssertableInertia $inertia) => $inertia->component('errors/forbidden'));
    }

    public function test_each_permission_opens_only_its_own_action(): void
    {
        $f = $this->office(61);
        $this->actingAs($this->staff($f))->postJson($this->url($f), $this->input())->assertStatus(303);
        $id = $this->id('CASH-1', 61);
        $actions = [
            Permission::CREATE_FINANCIAL_ACCOUNTS => fn () => $this->postJson($this->url($f), []),
            Permission::UPDATE_FINANCIAL_ACCOUNTS => fn () => $this->putJson($this->url($f, "/$id"), []),
            Permission::ARCHIVE_FINANCIAL_ACCOUNTS => fn () => $this->patchJson($this->url($f, "/$id/archive")),
            Permission::RESTORE_FINANCIAL_ACCOUNTS => fn () => $this->patchJson($this->url($f, "/$id/restore")),
            Permission::REVEAL_FINANCIAL_ACCOUNTS => fn () => $this->postJson($this->url($f, "/$id/reveal")),
        ];
        foreach (array_keys($actions) as $granted) {
            $this->actingAs($this->staff($f, [Permission::VIEW_FINANCIAL_ACCOUNTS, $granted]));
            foreach ($actions as $permission => $call) {
                $status = $call()->getStatusCode();
                $permission === $granted ? $this->assertNotSame(403, $status, $permission) : $this->assertSame(403, $status, "$granted opened $permission");
            }
            // Without the view permission the action permission alone opens nothing.
            $this->actingAs($this->staff($f, [$granted]));
            $this->assertSame(403, $actions[$granted]()->getStatusCode(), $granted);
        }
    }

    public function test_archive_and_restore_rules_keep_the_code_and_fail_closed_for_later_tables(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        $this->actingAs($user)->postJson($this->url($f), $this->input(['is_default' => true]))->assertStatus(303);
        $id = $this->id('CASH-1', 61);
        $url = $this->url($f, "/$id");

        $this->actingAs($user)->patchJson("$url/archive")->assertStatus(422)->assertJsonValidationErrors('account');
        $this->actingAs($user)->putJson($url, $this->changes(['is_active' => false]))->assertStatus(303);

        Schema::rename('patient_payments', 'retained_payments');
        Schema::create('patient_payments', fn ($table) => $table->unsignedBigInteger('financial_account_id'));
        DB::table('patient_payments')->insert(['financial_account_id' => $id]);
        $this->actingAs($user)->patchJson("$url/archive")->assertStatus(422);
        Schema::drop('patient_payments');
        Schema::rename('retained_payments', 'patient_payments');
        Schema::rename('financial_transfers', 'retained_transfers');
        Schema::create('financial_transfers', fn ($table) => $table->unsignedBigInteger('from_account_id'));
        $this->actingAs($user)->patchJson("$url/archive")->assertStatus(422);
        Schema::drop('financial_transfers');
        Schema::rename('retained_transfers', 'financial_transfers');

        $this->actingAs($user)->patchJson("$url/archive")->assertStatus(303);
        $this->assertSoftDeleted('financial_accounts', ['id' => $id]);
        $this->actingAs($user)->getJson($this->url($f))->assertJsonCount(0, 'data');
        $this->actingAs($user)->getJson($this->url($f).'?status=archived')->assertJsonCount(1, 'data');
        $this->actingAs($user)->putJson($url, $this->changes())->assertStatus(404);
        $this->actingAs($user)->postJson("$url/reveal")->assertStatus(404);
        $this->actingAs($user)->postJson($this->url($f), $this->input())->assertStatus(422)->assertJsonValidationErrors('code');

        DB::table('currencies')->where('code', 'AFN')->update(['is_active' => false]);
        $this->actingAs($user)->patchJson("$url/restore")->assertStatus(422);
        DB::table('currencies')->where('code', 'AFN')->update(['is_active' => true]);
        DB::table('clinic_legal_entities')->where('id', $f['entity'])->update(['registration_status' => 'retired']);
        $this->actingAs($user)->patchJson("$url/restore")->assertStatus(422);
        $this->assertSoftDeleted('financial_accounts', ['id' => $id]);
    }

    public function test_an_audit_failure_rolls_every_write_back(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        $this->actingAs($user)->postJson($this->url($f), $this->input(['code' => 'KEEP', 'is_default' => true]))->assertStatus(303);
        DB::unprepared("CREATE TRIGGER fail_account_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action LIKE 'financial_account.%' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");

        $this->actingAs($user)->postJson($this->url($f), $this->input(['code' => 'NEW', 'is_default' => true]))->assertStatus(500);
        $this->actingAs($user)->putJson($this->url($f, '/'.$this->id('KEEP', 61)), $this->changes(['account_name' => 'Changed']))->assertStatus(500);
        $this->actingAs($user)->postJson($this->url($f, '/'.$this->id('KEEP', 61).'/reveal'))->assertStatus(500);
        $this->assertSame(1, FinancialAccount::count());
        $keep = FinancialAccount::firstOrFail();
        $this->assertSame('Front desk cash', $keep->account_name);
        $this->assertTrue($keep->is_default);
    }

    public function test_search_filters_sorting_and_pagination(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        foreach ([['A-1', 'Cash box', 'cash', 'AFN', 'branch', true], ['B-2', 'Main bank', 'bank', 'USD', 'entity', true], ['C-3', 'Old 100% wallet', 'mobile_wallet', 'AFN', 'branch', false]] as [$code, $name, $type, $currency, $scope, $active]) {
            $this->actingAs($user)->postJson($this->url($f), $this->input(['code' => $code, 'account_name' => $name, 'account_type' => $type,
                'currency_code' => $currency, 'scope' => $scope, 'is_active' => $active]))->assertStatus(303);
        }
        $codes = fn (string $query) => $this->actingAs($user)->getJson($this->url($f).$query)->assertOk()->json('data.*.code');

        $this->assertSame(['A-1', 'B-2', 'C-3'], $codes(''));
        $this->assertSame(['B-2'], $codes('?q=bank'));
        $this->assertSame(['C-3'], $codes('?q=100%25'));
        $this->assertSame([], $codes('?q=TOPSECRET'));
        $this->assertSame(['B-2'], $codes('?account_type=bank'));
        $this->assertSame(['A-1', 'C-3'], $codes('?currency_code=AFN'));
        $this->assertSame(['B-2'], $codes('?scope=entity'));
        $this->assertSame(['A-1', 'C-3'], $codes('?scope=branch'));
        $this->assertSame(['C-3'], $codes('?status=inactive'));
        $this->assertSame(['C-3', 'B-2', 'A-1'], $codes('?sort=code&dir=desc'));
        $this->assertSame(['A-1', 'B-2', 'C-3'], $codes('?sort=account_name'));
        $page = $this->actingAs($user)->getJson($this->url($f).'?per_page=10&page=2')->assertOk();
        $page->assertJsonPath('total', 3)->assertJsonPath('current_page', 2)->assertJsonCount(0, 'data');
        foreach (['?sort=account_identifier_encrypted', '?status=deleted', '?per_page=1000', '?account_type=x'] as $bad) {
            $this->actingAs($user)->getJson($this->url($f).$bad)->assertStatus(422);
        }
    }
}
