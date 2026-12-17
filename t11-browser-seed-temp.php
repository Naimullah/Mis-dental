<?php

require __DIR__.'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = Illuminate\Support\Facades\DB::connection();
if ($app->configurationIsCached() || !$app->environment('testing') ||
    $db->getDriverName() !== 'sqlite' || $db->getDatabaseName() !== getenv('DB_DATABASE') ||
    $db->getDatabaseName() !== getenv('TEMP').'\codex-t11-review\browser.sqlite' ||
    (int) $db->selectOne('PRAGMA foreign_keys')->foreign_keys !== 1) {
    throw new RuntimeException('Unsafe test database configuration.');
}
echo json_encode($db->select('PRAGMA database_list')).PHP_EOL;
if (in_array('--seed', $argv, true)) {
    (new Database\Seeders\LocaleSeeder)->run();
    App\Models\Users\User::factory()->create(['name' => 'Preference Tester', 'username' => 't11-tester', 'email' => 't11-tester@example.test', 'password' => 'Temporary-T11-Test!']);
    $other = App\Models\Users\User::factory()->create(['name' => 'Isolation Tester', 'username' => 't11-other', 'email' => 't11-other@example.test', 'password' => 'Temporary-T11-Test!']);
    $other->forceFill(['preferred_calendar_code' => 'gregory', 'preferred_time_zone' => 'UTC'])->saveOrFail();
}
