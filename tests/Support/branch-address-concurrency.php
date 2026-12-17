<?php

// Run only after BranchAddressTest on a dedicated, disposable PostgreSQL instance.
use App\Models\Clinics\Clinic;
use App\Models\Users\User;
use App\Services\Clinics\BranchAddressService;
use App\Services\Clinics\BranchService;
use App\Services\Clinics\ClinicService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing')
    || DB::getDriverName() !== 'pgsql'
    || DB::connection()->getConfig('host') !== '127.0.0.1'
    || ! preg_match('/\At0202_acceptance_[a-f0-9]{12}\z/', DB::connection()->getConfig('database'))) {
    throw new RuntimeException('A dedicated disposable loopback PostgreSQL test database is required.');
}

if (($argv[1] ?? '') === 'write') {
    [$script, $mode, $actorId, $clinicId, $branchId, $city] = $argv;
    $actor = User::findOrFail((int) $actorId);
    config(['role-permissions.owner_user_id' => $actor->id]);
    app(BranchAddressService::class)->create($actor, (int) $clinicId, (int) $branchId, [
        'address_type' => 'operating', 'city_or_locality' => $city, 'street_address' => 'Test street', 'is_primary' => true,
    ]);
    exit(0);
}

DB::table('locales')->insertOrIgnore(['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true]);
DB::table('countries')->insertOrIgnore(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
$actor = User::factory()->create();
config(['role-permissions.owner_user_id' => $actor->id]);
$clinic = app(ClinicService::class)->create($actor, [
    'code' => 'T0202-RACE', 'name' => 'Concurrency fixture', 'facility_type' => 'dental_clinic',
    'ownership_type' => 'private', 'default_locale_code' => 'en',
]);
$branch = app(BranchService::class)->create($actor, $clinic->id, ['code' => 'RACE', 'name' => 'Race test', 'country_iso2' => 'AF']);
$workers = array_map(fn (string $city): Process => new Process([
    PHP_BINARY, __FILE__, 'write', (string) $actor->id, (string) $clinic->id, (string) $branch->id, $city,
], base_path(), timeout: 20), ['First', 'Second']);

try {
    DB::transaction(function () use ($clinic, $workers): void {
        Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
        foreach ($workers as $worker) {
            $worker->start();
        }

        $deadline = microtime(true) + 10;
        do {
            DB::select('SELECT pg_stat_clear_snapshot()');
            $waiting = DB::selectOne(<<<'SQL'
                SELECT count(*) AS total FROM pg_stat_activity
                WHERE datname = current_database() AND wait_event_type = 'Lock'
                    AND query LIKE '%from "clinics"%for update%'
                SQL);
            if ((int) $waiting->total === 2) {
                return;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);

        throw new RuntimeException('The two workers did not overlap at the clinic row lock.');
    });

    foreach ($workers as $worker) {
        if ($worker->wait() !== 0) {
            throw new RuntimeException($worker->getErrorOutput().$worker->getOutput());
        }
    }
    $addresses = DB::table('branch_addresses')->where('branch_id', $branch->id);
    $audits = DB::table('audit_logs')->where('clinic_id', $clinic->id)->where('action', 'branch.address_created');
    if ($addresses->count() !== 2 || $addresses->where('is_primary', true)->count() !== 1 || $audits->count() !== 2) {
        throw new RuntimeException('Concurrent writes did not retain exactly one primary address and two creation audits.');
    }
    echo 'PostgreSQL concurrency passed: two overlapping writes, one primary, two audits.'.PHP_EOL;
} finally {
    foreach ($workers as $worker) {
        if ($worker->isRunning()) {
            $worker->stop();
        }
    }
}
