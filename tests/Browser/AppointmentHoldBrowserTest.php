<?php

namespace Tests\Browser;

use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\Process\Process;
use Tests\Support\BuildsAppointmentBranch;
use Tests\TestCase;

// Opt in with a production build, PLAYWRIGHT_CORE_PATH and CHROME_PATH.
final class AppointmentHoldBrowserTest extends TestCase
{
    use BuildsAppointmentBranch;

    private const ALL = [
        Permission::VIEW_APPOINTMENT_HOLDS, Permission::CREATE_APPOINTMENT_HOLDS, Permission::UPDATE_APPOINTMENT_HOLDS,
        Permission::VIEW_APPOINTMENTS, Permission::CREATE_APPOINTMENTS,
    ];

    public function test_staff_reserve_release_restore_and_book_through_the_browser(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertFileExists(public_path('build/manifest.json'));
        $this->assertFileDoesNotExist(public_path('hot'));

        $file = tempnam(sys_get_temp_dir(), 'holds-browser-');
        $this->assertIsString($file);
        config(['database.connections.hold_browser' => [
            'driver' => 'sqlite', 'database' => $file, 'foreign_key_constraints' => true,
        ]]);
        try {
            DB::usingConnection('hold_browser', function () use ($file): void {
                $this->artisan('migrate', ['--database' => 'hold_browser'])->assertSuccessful();
                [$user, $branch, $patient, $dentist, $service] = $this->world();
                [$denied] = $this->staff(41, [], $branch);
                $password = bin2hex(random_bytes(24));
                DB::table('users')->whereIn('id', [$user->id, $denied->id])->update(['password' => Hash::make($password)]);
                DB::table('clinic_branches')->where('id', $branch->id)->update(['time_zone' => 'Asia/Kabul']);
                $room = $this->room(41, $branch);
                $this->browse($file, [
                    'path' => "/clinics/41/branches/{$branch->id}/appointment-holds",
                    'email' => $user->email, 'denied' => $denied->email, 'password' => $password,
                    'patient' => $patient, 'dentist' => $dentist, 'room' => $room,
                    'service' => $service, 'day' => $this->monday(),
                ]);

                $this->assertSame(['released', 'converted'], DB::table('appointment_holds')
                    ->whereNull('deleted_at')->orderBy('id')->pluck('status')->all());
                $appointment = DB::table('appointments')->sole();
                $this->assertSame('confirmed', $appointment->status);
                $this->assertSame($room, $appointment->room_id);
                $this->assertSame($this->monday().' 03:30:00', $appointment->starts_at);
                $this->assertSame(['confirmed'], DB::table('appointment_events')->pluck('new_status')->all());
                $this->assertSame([
                    'appointment_hold.held', 'appointment_hold.released', 'appointment_hold.archived',
                    'appointment_hold.restored', 'appointment_hold.held', 'appointment_hold.converted',
                ], DB::table('audit_logs')->where('entity_type', 'appointment_hold')->orderBy('id')->pluck('action')->all());
            });
        } finally {
            DB::purge('hold_browser');
            unlink($file);
        }
    }

    /** @param array<string, string|int> $input */
    private function browse(string $file, array $input): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($socket);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $origin = 'http://'.$address;
        $server = new Process([
            PHP_BINARY, '-S', $address, base_path('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'),
        ], public_path(), [
            'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_URL' => $origin,
            'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)), 'LOG_CHANNEL' => 'stderr',
            'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $file, 'DB_URL' => '',
            'SESSION_DRIVER' => 'database', 'SESSION_COOKIE' => 'holds_'.bin2hex(random_bytes(8)),
            'SESSION_SECURE_COOKIE' => 'false', 'SESSION_DOMAIN' => 'null',
            'CACHE_STORE' => 'array', 'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'sync',
        ]);
        $worker = new Process(['node', __DIR__.'/appointment-holds.cjs'], base_path(), timeout: 100);
        $worker->setInput(json_encode(['origin' => $origin] + $input, JSON_THROW_ON_ERROR));
        $server->disableOutput();
        $server->start();
        try {
            $worker->run();
            $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput());
        } finally {
            $server->stop();
        }
    }
}
