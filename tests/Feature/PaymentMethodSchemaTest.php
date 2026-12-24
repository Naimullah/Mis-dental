<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\PaymentMethod;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Finance\PaymentMethodSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PaymentMethodSchemaTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    private function rejects(callable $write): void
    {
        try {
            $write();
            $this->fail('Invalid payment method write succeeded.');
        } catch (QueryException $error) {
            $this->assertSame('23000', (string) $error->getCode(), $error->getMessage());
        }
    }

    public function test_schema_and_empty_rollback(): void
    {
        $migration = require database_path('migrations/finance/2026_12_21_110000_create_payment_methods_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('payment_methods'));
        $migration->up();
        $this->assertSame(['code', 'english_name', 'is_active', 'deleted_at'], Schema::getColumnListing('payment_methods'));
        $this->assertSame([], Schema::getForeignKeys('payment_methods'));
        $this->assertTrue(Schema::hasIndex('payment_methods', ['code'], 'primary'));
        PaymentMethod::factory()->create();
        $this->expectExceptionMessage('Cannot drop retained payment methods.');
        $migration->down();
    }

    public function test_database_enforces_format_required_values_and_limits(): void
    {
        $valid = ['code' => 'A'.str_repeat('1', 39), 'english_name' => str_repeat('N', 160), 'is_active' => true];
        foreach ([
            'code' => [null, '', 'cash', '1CARD', 'A-B', "A\0B", 'A B', $valid['code'].'A'],
            'english_name' => [null, '', " \t", ' Untrimmed', "A\0B", $valid['english_name'].'N'],
            'is_active' => [null, 2, -1, 'yes'],
            'deleted_at' => ['2026-12-21 12:00:00'],
        ] as $field => $values) {
            foreach ($values as $value) {
                $this->rejects(fn () => DB::table('payment_methods')->insert([...$valid, $field => $value]));
            }
        }
        $this->assertTrue(DB::table('payment_methods')->insert($valid));
        $this->rejects(fn () => DB::table('payment_methods')->insert($valid));
    }

    public function test_factory_string_key_soft_delete_restore_and_retention(): void
    {
        $method = PaymentMethod::factory()->inactive()->create();
        $active = PaymentMethod::factory()->create();
        $this->assertTrue($active->fresh()->is_active);
        $this->assertSame([$active->code], PaymentMethod::active()->pluck('code')->all());
        $this->assertSame($method->code, $method->getKey());
        $this->rejects(fn () => DB::table('payment_methods')->where('code', $method->code)->update(['code' => 'RENAMED']));
        $this->rejects(fn () => $active->delete());
        $this->rejects(fn () => DB::table('payment_methods')->where('code', $method->code)->update(['deleted_at' => 'bad timestamp']));
        $this->assertTrue($method->delete());
        $this->assertNull(PaymentMethod::find($method->code));
        $this->assertTrue(PaymentMethod::onlyTrashed()->findOrFail($method->code)->trashed());
        $this->rejects(fn () => $method->forceDelete());
        $this->rejects(fn () => DB::statement('INSERT OR REPLACE INTO payment_methods (code, english_name, is_active) VALUES (?, ?, 1)', [$method->code, 'Replacement']));
        $this->rejects(fn () => DB::table('payment_methods')->where('code', $method->code)->update(['english_name' => 'Changed']));
        $this->rejects(fn () => DB::table('payment_methods')->where('code', $method->code)->update(['deleted_at' => null, 'is_active' => true]));
        $this->assertTrue($method->restore());
        $this->assertFalse($method->fresh()->is_active);
    }

    public function test_seed_is_protected_idempotent_and_audited(): void
    {
        $this->seed(PaymentMethodSeeder::class);
        $this->assertSame(['BANK_TRANSFER' => 'Bank transfer', 'CARD' => 'Card', 'CASH' => 'Cash'],
            PaymentMethod::active()->orderBy('code')->pluck('english_name', 'code')->all());
        foreach (PaymentMethod::all() as $method) {
            $method->update(['is_active' => false]);
            $this->rejects(fn () => $method->delete());
        }
        PaymentMethod::findOrFail('CASH')->update(['english_name' => 'Local cash']);
        $this->seed(PaymentMethodSeeder::class);
        $this->assertSame(0, PaymentMethod::active()->count());
        $this->assertSame('Local cash', PaymentMethod::findOrFail('CASH')->english_name);
        $logs = AuditLog::where('action', 'payment_method.created')->get();
        $this->assertCount(3, $logs);
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
    }

    public function test_seed_rolls_back_on_audit_failure(): void
    {
        DB::unprepared("CREATE TRIGGER fail_payment_audit BEFORE INSERT ON audit_logs WHEN NEW.entity_id = 'CARD' BEGIN SELECT RAISE(ABORT, 'Audit unavailable'); END");
        $this->rejects(fn () => $this->seed(PaymentMethodSeeder::class));
        $this->assertSame(0, PaymentMethod::withTrashed()->count());
        $this->assertSame(0, AuditLog::where('action', 'payment_method.created')->count());
    }
}
