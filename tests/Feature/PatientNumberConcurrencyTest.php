<?php

namespace Tests\Feature;

use App\Models\Users\User;
use App\Services\Patients\PatientNumberAllocator;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class PatientNumberConcurrencyTest extends TestCase
{
    public function test_allocator_refuses_to_run_outside_a_transaction(): void
    {
        $this->expectException(LogicException::class);
        app(PatientNumberAllocator::class)->allocate(1);
    }

    public function test_concurrent_registration_commits_distinct_patient_numbers(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $database = tempnam(sys_get_temp_dir(), 'patient-numbers-');
        $this->assertIsString($database);
        $barrier = $database.'.start';
        $workers = [];
        $previous = config('database.connections.sqlite');

        try {
            config(['database.connections.sqlite' => array_replace($previous, ['database' => $database, 'url' => null])]);
            DB::purge('sqlite');
            $this->assertSame(realpath($database), realpath(DB::selectOne('PRAGMA database_list')->file));
            $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);
            $this->artisan('migrate', ['--force' => true])->assertSuccessful();
            $this->ensureClinic(50);
            $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'TEST', 'name' => 'Test branch']);
            $actor = User::factory()->create();

            $command = [PHP_BINARY];
            if (! php_ini_loaded_file()) {
                $command = [...$command, '-d', 'extension_dir='.ini_get('extension_dir')];
                foreach (['pdo_sqlite', 'mbstring', 'openssl', 'fileinfo'] as $extension) {
                    $command = [...$command, '-d', 'extension='.$extension];
                }
            }

            foreach (range(1, 2) as $workerNumber) {
                $worker = new Process($command, base_path(), [
                    'APP_ENV' => 'testing',
                    'DB_CONNECTION' => 'sqlite',
                    'DB_DATABASE' => $database,
                    'DB_URL' => '',
                    'PATIENT_TEST_BRANCH' => (string) $branch,
                    'PATIENT_TEST_ACTOR' => (string) $actor->id,
                    'PATIENT_TEST_BARRIER' => $barrier,
                    'PATIENT_TEST_READY' => $database.'.ready-'.$workerNumber,
                ], <<<'PHP'
                    <?php
                    require 'vendor/autoload.php';
                    $app = require 'bootstrap/app.php';
                    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
                    $db = Illuminate\Support\Facades\DB::connection();
                    if (!$app->environment('testing') || $app->configurationIsCached() ||
                        $db->getDriverName() !== 'sqlite' || $db->getDatabaseName() !== getenv('DB_DATABASE') ||
                        realpath($db->selectOne('PRAGMA database_list')->file) !== realpath(getenv('DB_DATABASE')) ||
                        (int) $db->selectOne('PRAGMA foreign_keys')->foreign_keys !== 1) {
                        exit(2);
                    }
                    $db->statement('PRAGMA busy_timeout = 5000');
                    touch(getenv('PATIENT_TEST_READY'));
                    for ($attempt = 0; $attempt < 400 && !is_file(getenv('PATIENT_TEST_BARRIER')); $attempt++) {
                        usleep(25000);
                    }
                    if (!is_file(getenv('PATIENT_TEST_BARRIER'))) {
                        exit(3);
                    }
                    for ($attempt = 0; $attempt < 3; $attempt++) {
                        $db->transaction(function () use ($db): void {
                            $number = app(App\Services\Patients\PatientNumberAllocator::class)->allocate(50);
                            usleep(75000);
                            $db->table('patients')->insert([
                                'clinic_id' => 50, 'registered_at_branch_id' => (int) getenv('PATIENT_TEST_BRANCH'),
                                'patient_no' => $number, 'created_by' => (int) getenv('PATIENT_TEST_ACTOR'),
                                'first_name' => 'Synthetic', 'last_name' => 'Concurrent',
                                'birth_date_precision' => 'unknown', 'created_at' => now(), 'updated_at' => now(),
                            ]);
                        }, 3);
                    }
                    PHP, 30);
                $worker->start();
                $workers[] = $worker;
            }

            for ($attempt = 0; $attempt < 400; $attempt++) {
                if (is_file($database.'.ready-1') && is_file($database.'.ready-2')) {
                    break;
                }
                usleep(25000);
            }
            $this->assertFileExists($database.'.ready-1');
            $this->assertFileExists($database.'.ready-2');
            touch($barrier);
            foreach ($workers as $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());
            }

            $this->assertSame(
                ['PT-000001', 'PT-000002', 'PT-000003', 'PT-000004', 'PT-000005', 'PT-000006'],
                DB::table('patients')->orderBy('patient_no')->pluck('patient_no')->all(),
            );
            $this->assertDatabaseHas('patient_number_sequences', ['clinic_id' => 50, 'last_value' => 6]);
            $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
        } finally {
            foreach ($workers as $worker) {
                $worker->stop();
            }
            DB::purge('sqlite');
            config(['database.connections.sqlite' => $previous]);
            foreach ([$barrier, $database.'.ready-1', $database.'.ready-2', $database.'-wal', $database.'-shm', $database] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
}
