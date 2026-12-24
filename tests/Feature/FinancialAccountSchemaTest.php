<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\FinancialAccount;
use App\Models\Users\User;
use Database\Seeders\Finance\DemoFinancialAccountSeeder;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FinancialAccountSchemaTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    private const NOW = '2026-12-19 04:00:00';

    private int $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create()->id;
        foreach (['AFN', 'USD'] as $code) {
            DB::table('currencies')->insertOrIgnore(['code' => $code, 'english_name' => $code, 'minor_units' => 2, 'is_active' => true]);
        }
        DB::table('countries')->insertOrIgnore(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
    }

    /** @return array{clinic: int, entity: int, branch: int} */
    private function clinic(int $clinic): array
    {
        $this->ensureClinic($clinic);
        $entity = DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => $clinic, 'country_code' => 'AF', 'legal_name' => 'Operator '.$clinic,
            'registration_status' => 'registered', 'registration_number' => 'R'.$clinic, 'registered_at' => '2020-01-01',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => 'MAIN', 'name' => 'Test', 'status' => 'draft']);

        return ['clinic' => $clinic, 'entity' => $entity, 'branch' => $branch];
    }

    /**
     * @param  array{clinic: int, entity: int, branch: int}  $f
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function row(array $f, array $override = []): array
    {
        return $override + ['clinic_id' => $f['clinic'], 'legal_entity_id' => $f['entity'], 'branch_id' => null, 'code' => 'CASH-1',
            'account_name' => 'Synthetic cash box', 'account_type' => 'cash', 'currency_code' => 'AFN',
            'account_identifier_encrypted' => Crypt::encryptString('SYNTHETIC-0001'), 'is_default' => 0, 'allow_negative' => 0, 'is_active' => 1,
            'created_by' => $this->user, 'created_at' => self::NOW, 'updated_at' => self::NOW];
    }

    private function reject(callable $write): void
    {
        try {
            $write();
            $this->fail('Expected database constraint rejection.');
        } catch (QueryException $error) {
            $this->assertSame('23000', (string) $error->getCode());
        }
    }

    public function test_replay_indexes_model_factory_and_populated_rollback_refusal(): void
    {
        $migration = require database_path('migrations/finance/2026_12_21_100000_create_financial_accounts_table.php');
        $migration->down();
        $migration->up();
        $this->assertTrue(Schema::hasIndex('financial_accounts', ['clinic_id', 'code'], 'unique'));
        $this->assertTrue(Schema::hasIndex('financial_accounts', ['clinic_id', 'id'], 'unique'));
        $this->assertTrue(Schema::hasIndex('financial_accounts', ['clinic_id', 'legal_entity_id', 'id'], 'unique'));
        foreach ([['clinic_id'], ['clinic_id', 'legal_entity_id'], ['clinic_id', 'branch_id'], ['currency_code']] as $columns) {
            $this->assertTrue(Schema::hasIndex('financial_accounts', $columns), implode(',', $columns));
        }

        $f = $this->clinic(51);
        $account = FinancialAccount::factory()->state(['clinic_id' => 51, 'legal_entity_id' => $f['entity'], 'branch_id' => $f['branch'], 'created_by' => $this->user])->create();
        $account = $account->refresh();
        $this->assertTrue($account->is_active);
        $this->assertFalse($account->is_default);
        $this->assertSame($f['entity'], (int) $account->legalEntity->id);
        $this->assertSame($f['branch'], (int) $account->branch->id);
        $this->assertSame(51, (int) $account->clinic->id);
        $this->assertSame($this->user, (int) $account->creator->id);

        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    public function test_the_identifier_is_encrypted_hidden_and_plain_text_is_refused(): void
    {
        $f = $this->clinic(51);
        $account = new FinancialAccount(['account_name' => 'Box', 'account_identifier_encrypted' => 'SECRET-IDENTIFIER-77']);
        $account->forceFill(['clinic_id' => 51, 'legal_entity_id' => $f['entity'], 'code' => 'CASH-1', 'account_type' => 'cash',
            'currency_code' => 'AFN', 'created_by' => $this->user, 'created_at' => self::NOW, 'updated_at' => self::NOW])->save();

        $stored = (string) DB::table('financial_accounts')->value('account_identifier_encrypted');
        $this->assertStringNotContainsString('SECRET-IDENTIFIER-77', $stored);
        $this->assertSame('SECRET-IDENTIFIER-77', Crypt::decryptString($stored));
        $this->assertSame('SECRET-IDENTIFIER-77', FinancialAccount::first()->account_identifier_encrypted);
        $this->assertArrayNotHasKey('account_identifier_encrypted', FinancialAccount::first()->toArray());
        $this->assertStringNotContainsString('SECRET-IDENTIFIER-77', FinancialAccount::first()->toJson());

        foreach (['SECRET-IDENTIFIER-77', '', 'eyJpdiI6short', str_repeat('A', 9000)] as $bad) {
            $this->reject(fn () => DB::table('financial_accounts')->insert($this->row($f, ['code' => 'BAD', 'account_identifier_encrypted' => $bad])));
        }
        $this->expectException(DecryptException::class);
        Crypt::decryptString('not-an-encrypted-payload');
    }

    public function test_parents_are_restrictive_and_tenant_safe(): void
    {
        $a = $this->clinic(51);
        $b = $this->clinic(52);
        $table = DB::table('financial_accounts');
        $this->reject(fn () => $table->insert($this->row($a, ['legal_entity_id' => $b['entity']])));
        $this->reject(fn () => $table->insert($this->row($a, ['branch_id' => $b['branch']])));
        $this->reject(fn () => $table->insert($this->row($a, ['legal_entity_id' => 9999])));
        $this->reject(fn () => $table->insert($this->row($a, ['branch_id' => 9999])));
        $this->reject(fn () => $table->insert($this->row($a, ['clinic_id' => 9999])));
        $this->reject(fn () => $table->insert($this->row($a, ['currency_code' => 'ZZZ'])));
        $this->reject(fn () => $table->insert($this->row($a, ['created_by' => 999999])));
        foreach (['legal_entity_id', 'clinic_id', 'currency_code', 'created_by', 'created_at', 'updated_at'] as $column) {
            $this->reject(fn () => $table->insert($this->row($a, [$column => null])));
        }
        $table->insert($this->row($a, ['branch_id' => $a['branch']]));
        $table->insert($this->row($b, ['code' => 'CASH-1']));

        $this->reject(fn () => DB::table('clinic_legal_entities')->where('id', $a['entity'])->delete());
        $this->reject(fn () => DB::table('clinic_branches')->where('id', $a['branch'])->delete());
        $this->reject(fn () => DB::table('currencies')->where('code', 'AFN')->delete());
        $this->assertSame(2, $table->count());
    }

    public function test_field_bounds_and_code_uniqueness_within_the_clinic(): void
    {
        $a = $this->clinic(51);
        $b = $this->clinic(52);
        $table = DB::table('financial_accounts');
        foreach ([null, '', ' ', 'cash-1', 'CASH 1', "C\0", '-C', '_C', str_repeat('C', 41)] as $bad) {
            $this->reject(fn () => $table->insert($this->row($a, ['code' => $bad])));
        }
        foreach ([null, '', '   ', "A\0B", "A\nB", "A\tB", str_repeat('n', 181)] as $bad) {
            $this->reject(fn () => $table->insert($this->row($a, ['code' => 'OK', 'account_name' => $bad])));
        }
        foreach ([null, '', 'Cash', 'crypto', 'wallet'] as $bad) {
            $this->reject(fn () => $table->insert($this->row($a, ['code' => 'OK', 'account_type' => $bad])));
        }
        foreach ([null, 2, -1] as $column) {
            foreach (['is_default', 'allow_negative', 'is_active'] as $flag) {
                $this->reject(fn () => $table->insert($this->row($a, ['code' => 'OK', $flag => $column])));
            }
        }
        foreach (['2026-12-19', '2026-12-19T04:00:00Z', '2026-13-01 00:00:00', 'yesterday'] as $bad) {
            $this->reject(fn () => $table->insert($this->row($a, ['code' => 'OK', 'created_at' => $bad])));
            $this->reject(fn () => $table->insert($this->row($a, ['code' => 'OK', 'updated_at' => $bad])));
        }
        $this->assertSame(0, $table->count());

        $table->insert($this->row($a, ['code' => 'A-1_B']));
        $this->reject(fn () => $table->insert($this->row($a, ['code' => 'A-1_B', 'account_type' => 'bank'])));
        $table->insert($this->row($b, ['code' => 'A-1_B']));
        foreach (['cash', 'bank', 'mobile_wallet', 'card_settlement', 'other'] as $i => $type) {
            $table->insert($this->row($a, ['code' => 'T'.$i, 'account_type' => $type]));
        }
        $table->insert($this->row($a, ['code' => 'NAME-MAX', 'account_name' => str_repeat('ن', 180)]));
        $this->assertSame(1, (int) DB::table('financial_accounts')->where('code', 'A-1_B')->where('clinic_id', 51)->value('is_active'));
    }

    public function test_one_active_default_per_scope(): void
    {
        $a = $this->clinic(51);
        $table = DB::table('financial_accounts');
        $table->insert($this->row($a, ['code' => 'D1', 'is_default' => 1]));
        $this->reject(fn () => $table->insert($this->row($a, ['code' => 'D2', 'is_default' => 1])));
        $table->insert($this->row($a, ['code' => 'D2', 'is_default' => 1, 'currency_code' => 'USD']));
        $table->insert($this->row($a, ['code' => 'D3', 'is_default' => 1, 'branch_id' => $a['branch']]));
        $this->reject(fn () => $table->insert($this->row($a, ['code' => 'D4', 'is_default' => 1, 'branch_id' => $a['branch']])));
        $table->insert($this->row($a, ['code' => 'D5']));
        $this->reject(fn () => DB::table('financial_accounts')->where('code', 'D5')->update(['is_default' => 1]));
        $this->reject(fn () => $table->insert($this->row($a, ['code' => 'D6', 'is_default' => 1, 'is_active' => 0, 'currency_code' => 'USD', 'branch_id' => $a['branch']])));

        $other = $this->clinic(52);
        $table->insert($this->row($other, ['code' => 'D1', 'is_default' => 1]));
        DB::table('financial_accounts')->where('code', 'D1')->where('clinic_id', 51)->update(['is_default' => 0]);
        DB::table('financial_accounts')->where('code', 'D5')->update(['is_default' => 1]);
        $this->assertSame(1, DB::table('financial_accounts')->where('clinic_id', 51)->where('code', 'D5')->where('is_default', 1)->count());
    }

    public function test_identity_is_fixed_content_changes_and_rows_are_never_deleted(): void
    {
        $a = $this->clinic(51);
        $b = $this->clinic(52);
        $id = DB::table('financial_accounts')->insertGetId($this->row($a, ['is_default' => 1]));
        $row = fn () => DB::table('financial_accounts')->where('id', $id);

        foreach ([['id' => $id + 10], ['clinic_id' => 52], ['legal_entity_id' => $b['entity']], ['branch_id' => $a['branch']], ['code' => 'OTHER'],
            ['account_type' => 'bank'], ['currency_code' => 'USD'], ['created_by' => User::factory()->create()->id], ['created_at' => '2020-01-01 00:00:00']] as $change) {
            $this->reject(fn () => $row()->update($change));
        }
        $row()->update(['account_name' => 'Renamed', 'allow_negative' => 1, 'updated_at' => '2026-12-19 05:00:00',
            'account_identifier_encrypted' => Crypt::encryptString('SYNTHETIC-0002')]);
        $this->assertSame('Renamed', $row()->value('account_name'));
        $this->assertSame('SYNTHETIC-0002', Crypt::decryptString((string) $row()->value('account_identifier_encrypted')));
        $this->reject(fn () => $row()->delete());
        $this->reject(fn () => DB::table('financial_accounts')->where('id', $id)->update(['deleted_at' => 'bad']));
        $this->assertSame(1, DB::table('financial_accounts')->count());
    }

    public function test_archived_accounts_are_inactive_unchanged_and_restore_only_as_inactive(): void
    {
        $a = $this->clinic(51);
        $this->reject(fn () => DB::table('financial_accounts')->insert($this->row($a, ['deleted_at' => self::NOW, 'is_active' => 0])));
        $id = DB::table('financial_accounts')->insertGetId($this->row($a, ['code' => 'ARCH']));
        $row = fn () => DB::table('financial_accounts')->where('id', $id);

        $this->reject(fn () => $row()->update(['deleted_at' => self::NOW]));
        $row()->update(['deleted_at' => self::NOW, 'is_active' => 0]);
        $this->reject(fn () => $row()->update(['is_active' => 1]));
        $this->reject(fn () => $row()->update(['account_name' => 'Changed while archived']));
        $this->reject(fn () => $row()->update(['deleted_at' => '2026-12-20 00:00:00']));
        $this->reject(fn () => $row()->update(['is_default' => 1]));
        $this->reject(fn () => $row()->delete());
        $this->reject(fn () => DB::table('financial_accounts')->insert($this->row($a, ['code' => 'ARCH'])));

        $row()->update(['deleted_at' => null]);
        $this->assertSame(0, (int) $row()->value('is_active'));
        $row()->update(['is_active' => 1]);
        $this->assertSame(1, (int) $row()->value('is_active'));
    }

    public function test_the_demo_seeder_is_idempotent_encrypted_audited_and_rolls_back_on_audit_failure(): void
    {
        $a = $this->clinic(51);
        DB::table('clinics')->where('id', 51)->update(['code' => 'DEMO-KABUL']);
        DB::table('clinic_branches')->where('id', $a['branch'])->update(['is_main_branch' => 1, 'legal_entity_id' => $a['entity']]);
        $role = DB::table('roles')->insertGetId(['code' => 'platform_admin', 'name' => 'Platform admin', 'scope' => 'platform', 'is_system' => true]);
        DB::table('user_roles')->insert(['user_id' => $this->user, 'role_id' => $role, 'assigned_at' => now()]);

        $this->seed(DemoFinancialAccountSeeder::class);
        $this->seed(DemoFinancialAccountSeeder::class);
        $this->assertSame(2, FinancialAccount::count());
        $cash = FinancialAccount::where('code', 'CASH-AFN')->firstOrFail();
        $this->assertSame($a['branch'], (int) $cash->branch_id);
        $this->assertTrue($cash->is_default);
        $this->assertSame('DEMO-CASH-0001', $cash->account_identifier_encrypted);
        $this->assertNull(FinancialAccount::where('code', 'BANK-USD')->value('branch_id'));
        $this->assertStringNotContainsString('DEMO-', (string) DB::table('financial_accounts')->value('account_identifier_encrypted'));
        $this->assertSame(2, AuditLog::where('action', 'financial_account.created')->count());
        $this->assertStringNotContainsString('DEMO-CASH', AuditLog::where('action', 'financial_account.created')->get()->toJson());

        DB::table('financial_accounts')->update(['is_default' => 0]);
        DB::table('financial_accounts')->update(['deleted_at' => self::NOW, 'is_active' => 0]);
        $this->seed(DemoFinancialAccountSeeder::class);
        $this->assertSame(2, DB::table('financial_accounts')->count());

        DB::table('financial_accounts')->update(['deleted_at' => null]);
        DB::statement('DROP TRIGGER financial_accounts_no_delete');
        DB::table('financial_accounts')->delete();
        DB::unprepared("CREATE TRIGGER fail_account_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'financial_account.created' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->seed(DemoFinancialAccountSeeder::class);
            $this->fail('Expected audit failure.');
        } catch (\Throwable) {
            // expected
        }
        DB::unprepared('DROP TRIGGER fail_account_audit');
        $source = (string) file_get_contents(base_path('database/seeders/DemoDataSeeder.php'));
        $this->assertStringContainsString('DemoFinancialAccountSeeder::class,', $source);
        $this->assertSame(0, DB::table('financial_accounts')->count());
    }
}
