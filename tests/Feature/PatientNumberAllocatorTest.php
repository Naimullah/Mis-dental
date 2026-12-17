<?php

namespace Tests\Feature;

use App\Models\Clinics\Clinic;
use App\Services\Patients\PatientNumberAllocator;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use OverflowException;
use RuntimeException;
use Tests\TestCase;

class PatientNumberAllocatorTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertEmpty(DB::connection()->getConfig('url'));
        $this->assertSame('', DB::selectOne('PRAGMA database_list')->file);
        $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);
    }

    public function test_allocation_is_clinic_scoped_and_rolls_back_without_issuing_a_number(): void
    {
        $clinics = Clinic::factory()->count(2)->create();
        $allocator = app(PatientNumberAllocator::class);
        $next = fn (int $clinic): string => DB::transaction(fn () => $allocator->allocate($clinic));

        $this->assertSame('PT-000001', $next($clinics[0]->id));
        $this->assertSame('PT-000001', $next($clinics[1]->id));
        try {
            DB::transaction(function () use ($allocator, $clinics): void {
                $this->assertSame('PT-000002', $allocator->allocate($clinics[0]->id));
                throw new RuntimeException('Registration failed before commit.');
            });
            $this->fail('Expected the registration transaction to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Registration failed before commit.', $exception->getMessage());
        }

        $this->assertSame('PT-000002', $next($clinics[0]->id));
        $this->assertSame('PT-000003', $next($clinics[0]->id));
        $this->assertDatabaseHas('patient_number_sequences', ['clinic_id' => $clinics[1]->id, 'last_value' => 1]);
    }

    public function test_counter_guards_prevent_reset_replacement_and_deletion(): void
    {
        $clinic = Clinic::factory()->create();
        $allocator = app(PatientNumberAllocator::class);
        $this->assertSame('PT-000001', $allocator->allocate($clinic->id));
        $this->assertSame('PT-000002', $allocator->allocate($clinic->id));
        $sequence = fn () => DB::table('patient_number_sequences')->where('clinic_id', $clinic->id);
        $this->assertSame(2, (int) $sequence()->value('last_value'));
        foreach ([
            'reset' => fn () => $sequence()->update(['last_value' => 1]),
            'delete' => fn () => $sequence()->delete(),
            'replace' => fn () => DB::statement('INSERT OR REPLACE INTO patient_number_sequences (clinic_id, last_value) VALUES (?, 1)', [$clinic->id]),
        ] as $name => $operation) {
            try {
                $operation();
                $this->fail('A retained patient counter was reset or removed.');
            } catch (QueryException) {
                $this->assertSame(2, (int) $sequence()->value('last_value'), $name);
            }
        }
    }

    public function test_numbers_expand_past_six_digits_and_fail_at_exhaustion(): void
    {
        $clinics = Clinic::factory()->count(2)->create();
        DB::table('patient_number_sequences')->insert([
            ['clinic_id' => $clinics[0]->id, 'last_value' => 999999],
            ['clinic_id' => $clinics[1]->id, 'last_value' => PHP_INT_MAX],
        ]);
        $allocator = app(PatientNumberAllocator::class);
        $this->assertSame('PT-1000000', $allocator->allocate($clinics[0]->id));
        $this->expectException(OverflowException::class);
        $allocator->allocate($clinics[1]->id);
    }

}
