<?php

namespace Tests\Feature;

use App\Models\Branches\ClinicBranch;
use App\Models\Patients\Patient;
use App\Models\Users\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class PatientBranchAccessServiceConcurrencyTest extends TestCase
{
    public function test_concurrent_grant_calls_commit_only_one_grant_and_one_signed_event(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $database = tempnam(sys_get_temp_dir(), 'grant-service-');
        $this->assertIsString($database);
        $original = config('database.connections.sqlite');
        $workers = [];

        try {
            config(['database.connections.sqlite' => array_replace($original, ['database' => $database, 'url' => null])]);
            DB::purge('sqlite');
            $this->assertSame(realpath($database), realpath(DB::selectOne('PRAGMA database_list')->file));
            $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);
            $this->artisan('migrate')->assertSuccessful();
            $this->ensureClinic(50);
            $branch = ClinicBranch::query()->findOrFail(DB::table('clinic_branches')
                ->insertGetId(['clinic_id' => 50, 'code' => 'PBA', 'name' => 'Fixture']));
            $actor = User::factory()->create(['scope' => 'clinic']);
            DB::table('user_branch_memberships')->insert([
                'clinic_id' => 50, 'branch_id' => $branch->id, 'user_id' => $actor->id,
                'starts_at' => now('UTC')->subDay()->toDateTimeString(), 'status' => 'active',
            ]);
            $patient = Patient::factory()->registeredAt($branch, $actor, 'PT-000001')->create();

            $command = [PHP_BINARY];
            if (! php_ini_loaded_file()) {
                $command = [...$command, '-d', 'extension_dir='.ini_get('extension_dir')];
                foreach (['pdo_sqlite', 'mbstring', 'openssl', 'fileinfo'] as $extension) {
                    $command = [...$command, '-d', 'extension='.$extension];
                }
            }
            foreach ([1, 2] as $number) {
                $worker = new Process($command, base_path(), [
                    'APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database, 'DB_URL' => '',
                    'GRANT_TEST_ACTOR' => (string) $actor->id, 'GRANT_TEST_BRANCH' => (string) $branch->id,
                    'GRANT_TEST_PATIENT' => (string) $patient->id, 'GRANT_TEST_NUMBER' => (string) $number,
                ], <<<'PHP'
                    <?php
                    require 'vendor/autoload.php';
                    $app = require 'bootstrap/app.php';
                    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
                    $db = Illuminate\Support\Facades\DB::connection();
                    $path = getenv('DB_DATABASE');
                    if (!$app->environment('testing') || $app->configurationIsCached() ||
                        $db->getDriverName() !== 'sqlite' || $db->getDatabaseName() !== $path ||
                        realpath($db->selectOne('PRAGMA database_list')->file) !== realpath($path) ||
                        (int) $db->selectOne('PRAGMA foreign_keys')->foreign_keys !== 1) exit(2);
                    $actor = App\Models\Users\User::findOrFail((int) getenv('GRANT_TEST_ACTOR'));
                    Illuminate\Support\Facades\Auth::setUser($actor);
                    Illuminate\Support\Facades\Gate::define(App\Services\PatientBranchAccessService::GRANT, fn ($user) => $user->is($actor));
                    // Start both calls together. The wait is before the transaction: SQLite runs one writer at a time.
                    touch($path.'.ready-'.getenv('GRANT_TEST_NUMBER'));
                    for ($i = 0; !is_file($path.'.ready-1') || !is_file($path.'.ready-2'); $i++) {
                        if ($i === 400) throw new RuntimeException('Both grant workers did not start.');
                        usleep(25000);
                    }
                    try {
                        app(App\Services\PatientBranchAccessService::class)->grant(
                            50, (int) getenv('GRANT_TEST_BRANCH'), (int) getenv('GRANT_TEST_PATIENT'), (int) getenv('GRANT_TEST_BRANCH'),
                            ['grant_basis'=>'manual_approval','purpose'=>'care','expires_at'=>now('UTC')->addDay()->toDateTimeString()],
                        );
                        echo 'committed';
                    } catch (Illuminate\Validation\ValidationException $e) {
                        if (!isset($e->errors()['branch_id']) && !isset($e->errors()['grant'])) exit(3);
                        echo 'refused';
                    }
                    PHP, 30);
                $worker->start();
                $workers[] = $worker;
            }
            foreach ($workers as $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());
            }
            $this->assertEqualsCanonicalizing(['committed', 'refused'], array_map(fn (Process $worker) => trim($worker->getOutput()), $workers));
            $this->assertDatabaseCount('patient_branch_access', 1);
            $event = \App\Models\Audit\AuditLog::query()->where('entity_type', 'patient_branch_access')->sole();
            $this->assertTrue(app(\App\Services\Audit\AuditTrail::class)->verify($event));
            $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
        } finally {
            foreach ($workers as $worker) {
                $worker->stop();
            }
            DB::purge('sqlite');
            config(['database.connections.sqlite' => $original]);
            foreach ([$database.'.ready-1', $database.'.ready-2', $database.'-wal', $database.'-shm', $database] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
}
