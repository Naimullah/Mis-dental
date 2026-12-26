<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Branches\ClinicBranch;
use App\Models\ClinicRooms\ClinicRoom;
use App\Models\ClinicRooms\ClinicRoomTranslation;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\ClinicRooms\ClinicRoomService;
use App\Services\ClinicRooms\ClinicRoomTranslationService;
use Database\Seeders\ClinicRooms\DemoClinicRoomTranslationSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ClinicRoomAccessTest extends TestCase
{
    use RefreshDatabase;

    private const ALL = [
        Permission::VIEW_CLINIC_ROOMS, Permission::CREATE_CLINIC_ROOMS, Permission::UPDATE_CLINIC_ROOMS,
        Permission::ARCHIVE_CLINIC_ROOMS, Permission::RESTORE_CLINIC_ROOMS,
    ];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    /** @return array<string, mixed> */
    private function input(array $override = []): array
    {
        return $override + ['code' => ' room-01 ', 'name' => 'Synthetic room', 'room_type' => 'treatment', 'is_active' => true];
    }

    private function url(ClinicBranch $branch, string $suffix = ''): string
    {
        return "/clinics/{$branch->clinic_id}/branches/{$branch->id}/rooms{$suffix}";
    }

    /** @return array{0: User, 1: ClinicBranch} */
    private function staff(int $clinic, ?array $permissions = null, ?ClinicBranch $branch = null): array
    {
        $this->ensureClinic($clinic);
        $branch ??= ClinicBranch::query()->findOrFail(DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => 'B'.random_int(10, 99999), 'name' => 'Test branch']));
        $user = User::factory()->create(['scope' => 'clinic']);
        $member = DB::table('user_branch_memberships')->insertGetId([
            'clinic_id' => $clinic, 'branch_id' => $branch->id, 'user_id' => $user->id,
            'starts_at' => now()->subDay()->utc()->format('Y-m-d H:i:s'), 'status' => 'active',
        ]);
        $role = DB::table('roles')->insertGetId([
            'code' => 'rooms_'.$user->id, 'name' => 'Room staff', 'scope' => 'clinic', 'clinic_id' => $clinic, 'is_system' => false,
        ]);
        foreach ($permissions ?? self::ALL as $code) {
            $permission = Permission::query()->where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        }
        DB::table('user_branch_roles')->insert(['membership_id' => $member, 'role_id' => $role, 'assigned_by' => User::factory()->create()->id]);

        return [$user, $branch];
    }

    private const TRANSLATIONS = [
        Permission::VIEW_CLINIC_ROOMS, Permission::VIEW_CLINIC_ROOM_TRANSLATIONS,
        Permission::CREATE_CLINIC_ROOM_TRANSLATIONS, Permission::UPDATE_CLINIC_ROOM_TRANSLATIONS,
        Permission::ARCHIVE_CLINIC_ROOM_TRANSLATIONS, Permission::RESTORE_CLINIC_ROOM_TRANSLATIONS,
    ];

    public function test_room_translation_lifecycle_and_fallback(): void
    {
        [$staff,$branch] = $this->staff(41, self::TRANSLATIONS);
        $room = ClinicRoom::factory()->forBranch(41, $branch->id)->create();
        $code = DB::table('clinics')->where('id', 41)->value('default_locale_code');
        $url = $this->url($branch, "/$room->id/translations");
        $input = ['locale_code' => $code, 'display_name' => 'First'];
        $this->actingAs($staff)->postJson($url, $input)->assertRedirect();
        $this->postJson($url, $input)->assertUnprocessable();
        $this->putJson($url, ['display_name' => str_repeat('a', 161)] + $input)->assertUnprocessable();
        $this->putJson($url, ['display_name' => 'Second'] + $input)->assertRedirect();
        $editor = fn () => app(ClinicRoomTranslationService::class)->editor($staff, $branch, $room->id, 'missing')['displayName'];
        $this->assertSame('Second', $editor());
        $this->withoutVite()->get($this->url($branch, "/$room->id/edit"))->assertOk();
        $key = ['locale_code' => $code];
        $this->patchJson("$url/archive", $key)->assertRedirect();
        $this->assertSame($room->name, $editor());
        $this->postJson($url, $input)->assertUnprocessable();
        $this->patchJson("$url/restore", $key)->assertRedirect();
        $this->patchJson("$url/restore", $key)->assertUnprocessable();
        $this->assertSame('Second', $editor());
        foreach (['created', 'updated', 'archived', 'restored'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['clinic_id' => 41, 'action' => "clinic_room_translation.$event"]);
        }
    }

    public function test_translation_audit_failure_rolls_back_and_demo_seed_is_repeatable(): void
    {
        [$staff, $branch] = $this->staff(41, self::TRANSLATIONS);
        DB::table('clinics')->where('id', 41)->update(['code' => 'DEMO-KABUL']);
        DB::table('locales')->insertOrIgnore(['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true]);
        $room = ClinicRoom::factory()->forBranch(41, $branch->id)->create(['code' => 'ROOM-01', 'name' => 'Demo consultation room']);
        $this->seed(DemoClinicRoomTranslationSeeder::class);
        $this->seed(DemoClinicRoomTranslationSeeder::class);
        $this->assertSame(1, ClinicRoomTranslation::where('locale_code', 'en')->count());
        $this->assertSame(ClinicRoomTranslation::count(), AuditLog::where('action', 'clinic_room_translation.created')->count());
        DB::unprepared("CREATE TRIGGER fail_translation BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'clinic_room_translation.updated' BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
        try {
            app(ClinicRoomTranslationService::class)->change($staff, $branch, $room->id, 'update', ['locale_code' => 'en', 'display_name' => 'Rollback']);
            $this->fail('Expected audit failure');
        } catch (QueryException $error) {
            $this->assertStringContainsString('fixture failure', $error->getMessage());
            $this->assertSame($room->name, ClinicRoomTranslation::where('locale_code', 'en')->value('display_name'));
        }
    }

    public function test_translation_retention_and_parent_archive(): void
    {
        [$staff, $branch] = $this->staff(41, [...self::ALL, ...array_slice(self::TRANSLATIONS, 1)]);
        $room = ClinicRoom::factory()->forBranch(41, $branch->id)->create(['is_active' => false]);
        $code = DB::table('clinics')->where('id', 41)->value('default_locale_code');
        $key = ['locale_code' => $code];
        $url = $this->url($branch, "/$room->id");
        $this->actingAs($staff)->postJson("$url/translations", $key + ['display_name' => 'Room'])->assertRedirect();
        $this->patchJson("$url/archive")->assertUnprocessable();
        $this->patchJson("$url/translations/archive", $key)->assertRedirect();
        $this->patchJson("$url/archive")->assertRedirect();
        $this->patchJson("$url/translations/restore", $key)->assertNotFound();
        $this->assertDatabaseCount('clinic_room_translations', 1);
        $this->expectException(QueryException::class);
        DB::table('clinic_room_translations')->where('room_id', $room->id)->delete();
    }

    public function test_translation_scope_and_tenant_key(): void
    {
        [$staff,$branch] = $this->staff(41, self::TRANSLATIONS);
        [$denied] = $this->staff(41, self::ALL, $branch);
        $room = ClinicRoom::factory()->forBranch(41, $branch->id)->create();
        $code = DB::table('clinics')->where('id', 41)->value('default_locale_code');
        $input = ['locale_code' => $code, 'display_name' => 'First'];
        $url = $this->url($branch, "/$room->id");
        $this->actingAs($denied)->postJson("$url/translations", $input)->assertForbidden();
        $this->getJson("$url/edit")->assertForbidden();
        $this->actingAs($staff)->postJson("$url/translations", $input + ['clinic_id' => 42])->assertUnprocessable();
        ClinicRoomTranslation::factory()->forRoom($room, $code)->create();
        foreach ([41, 42] as $clinic) {
            [$other,$b] = $this->staff($clinic, self::TRANSLATIONS);
            $foreign = $this->url($b, "/$room->id");
            $this->actingAs($other)->getJson("$foreign/edit")->assertNotFound();
            $this->postJson("$foreign/translations", $input)->assertNotFound();
            $this->putJson("$foreign/translations", $input)->assertNotFound();
            $this->patchJson("$foreign/translations/archive", ['locale_code' => $code])->assertNotFound();
        }
        $second = ClinicRoom::factory()->forBranch(41, $branch->id)->create();
        $this->expectException(QueryException::class);
        DB::table('clinic_room_translations')->insert($input + ['clinic_id' => 42, 'room_id' => $second->id]);
    }

    public function test_create_update_archive_and_restore_are_audited_and_signed(): void
    {
        [$staff, $branch] = $this->staff(41);
        $url = $this->url($branch);
        $this->actingAs($staff)->post($url, $this->input())->assertRedirect()->assertSessionHasNoErrors();
        $room = ClinicRoom::sole();
        $this->assertSame(['ROOM-01', 'Synthetic room', 'TREATMENT', true, 41, $branch->id], [$room->code, $room->name, $room->room_type, $room->is_active, (int) $room->clinic_id, (int) $room->branch_id]);

        $this->put("$url/{$room->id}", ['name' => 'Renamed', 'room_type' => 'SURGERY', 'is_active' => false])->assertSessionHasNoErrors();
        $this->put("$url/{$room->id}", ['name' => 'Renamed', 'room_type' => 'SURGERY', 'is_active' => false])->assertSessionHasNoErrors();
        $this->patch("$url/{$room->id}/archive")->assertSessionHasNoErrors();
        $this->assertSoftDeleted($room);
        $this->patch("$url/{$room->id}/restore")->assertSessionHasNoErrors();
        $this->assertNull(ClinicRoom::find($room->id)->deleted_at);
        $this->assertFalse(ClinicRoom::find($room->id)->is_active);

        $this->assertSame(['clinic_room.created', 'clinic_room.updated', 'clinic_room.archived', 'clinic_room.restored'],
            AuditLog::where('entity_type', 'clinic_room')->orderBy('id')->pluck('action')->all());
        foreach (AuditLog::where('entity_type', 'clinic_room')->get() as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $changes = json_encode(DB::table('audit_log_changes')->get());
        $this->assertStringNotContainsString('Renamed', $changes);
        $this->assertStringNotContainsString('Synthetic room', $changes);
    }

    public function test_validation_rejects_bad_forbidden_and_duplicate_values(): void
    {
        [$staff, $branch] = $this->staff(41);
        $second = ClinicBranch::query()->findOrFail(DB::table('clinic_branches')->insertGetId(['clinic_id' => 41, 'code' => 'SECOND', 'name' => 'Second']));
        $url = $this->url($branch);
        $this->actingAs($staff);
        foreach ([
            ['code' => ''], ['code' => 'bad code'], ['code' => '-X'], ['code' => str_repeat('R', 41)], ['name' => ''], ['name' => '   '],
            ['name' => str_repeat('n', 181)], ['name' => "A\nB"], ['room_type' => ''], ['room_type' => 'LOUNGE'], ['is_active' => 'maybe'], ['is_active' => null],
        ] as $bad) {
            $this->from($url)->post($url, $this->input($bad))->assertSessionHasErrors();
        }
        foreach (['clinic_id' => 9, 'branch_id' => 9, 'id' => 9, 'deleted_at' => '2026-01-01'] as $field => $value) {
            $this->from($url)->post($url, $this->input([$field => $value]))->assertSessionHasErrors('request');
        }
        $this->assertDatabaseCount('clinic_rooms', 0);

        $this->post($url, $this->input())->assertSessionHasNoErrors();
        $this->from($url)->post($url, $this->input(['code' => 'ROOM-01']))->assertSessionHasErrors('code');
        $this->from($url)->post($this->url($second), $this->input(['code' => 'room-01']))->assertForbidden();
        [$other] = $this->staff(41, null, $second);
        $this->actingAs($other)->from($this->url($second))->post($this->url($second), $this->input())->assertSessionHasErrors('code');

        $room = ClinicRoom::sole();
        $this->actingAs($staff)->from($url)->put("$url/{$room->id}", ['code' => 'NEW', 'name' => 'x', 'room_type' => 'OTHER', 'is_active' => true])->assertSessionHasErrors('code');
        $this->from($url)->put("$url/{$room->id}", ['branch_id' => 2, 'name' => 'x', 'room_type' => 'OTHER', 'is_active' => true])->assertSessionHasErrors('request');
        $this->assertSame('ROOM-01', ClinicRoom::sole()->code);
        $this->assertSame($branch->id, (int) ClinicRoom::sole()->branch_id);

        $this->patch("$url/{$room->id}/archive")->assertSessionHasErrors('room');
        $room->update(['is_active' => false]);
        $this->patch("$url/{$room->id}/archive")->assertSessionHasNoErrors();
        $this->from($url)->post($url, $this->input(['code' => 'ROOM-01']))->assertSessionHasErrors('code');
        $this->from($url)->put("$url/{$room->id}", ['name' => 'x', 'room_type' => 'OTHER', 'is_active' => true])->assertNotFound();
    }

    public function test_archiving_checks_later_tables_and_fails_closed_on_unknown_shapes(): void
    {
        [$staff, $branch] = $this->staff(41);
        $room = ClinicRoom::factory()->forBranch(41, $branch->id)->create(['is_active' => false]);
        $url = $this->url($branch, "/{$room->id}/archive");
        $this->actingAs($staff);

        // The real treatment_sessions table now exists (078, retained rows): stand in a plain table of the same name so this test can
        // still insert and delete rows and rename its column. The real table is covered by the treatment session tests.
        // The commission source guard (131) reads the tables dropped here, and SQLite checks every trigger on a rename.
        DB::statement('DROP TRIGGER commission_source');
        DB::statement('DROP TABLE invoice_item_teeth');
        DB::statement('DROP TABLE invoice_items');
        DB::statement('DROP TABLE procedure_teeth');
        DB::statement('DROP TABLE session_procedure_events');
        DB::statement('DROP TABLE session_procedures');
        DB::statement('DROP TABLE treatment_session_events');
        DB::statement('DROP TABLE treatment_sessions');
        DB::statement('CREATE TABLE treatment_sessions (room_id INTEGER)');
        DB::table('treatment_sessions')->insert(['room_id' => $room->id]);
        $this->patch($url)->assertSessionHasErrors('room');
        DB::table('treatment_sessions')->delete();
        $this->patch($url)->assertSessionHasNoErrors();
        $this->assertSoftDeleted($room);

        $other = ClinicRoom::factory()->forBranch(41, $branch->id)->create(['is_active' => false]);
        DB::statement('ALTER TABLE treatment_sessions RENAME COLUMN room_id TO unknown_key');
        $this->patch($this->url($branch, "/{$other->id}/archive"))->assertSessionHasErrors('room');
        $this->assertNotSoftDeleted($other);
    }

    public function test_closed_or_suspended_branches_take_no_new_or_restored_rooms_and_usable_reflects_state(): void
    {
        [$staff, $branch] = $this->staff(41);
        $url = $this->url($branch);
        $this->actingAs($staff);
        $active = ClinicRoom::factory()->forBranch(41, $branch->id)->create();
        $archived = ClinicRoom::factory()->forBranch(41, $branch->id)->create(['is_active' => false]);
        $archived->delete();
        $service = app(ClinicRoomService::class);
        $this->assertTrue($service->usable(41, $branch->id, $active->id));
        $this->assertFalse($service->usable(41, $branch->id, $archived->id));
        $this->assertFalse($service->usable(42, $branch->id, $active->id));
        $this->assertFalse($service->usable(41, $branch->id + 99, $active->id));

        DB::table('clinic_branches')->where('id', $branch->id)->update(['status' => 'closed']);
        $this->assertFalse($service->usable(41, $branch->id, $active->id));
        $this->post($url, $this->input())->assertForbidden();
        $this->patch("$url/{$archived->id}/restore")->assertForbidden();
        $this->assertSoftDeleted($archived);

        DB::table('clinic_branches')->where('id', $branch->id)->update(['status' => 'suspended']);
        $this->patch("$url/{$archived->id}/restore")->assertForbidden();

        DB::table('clinic_branches')->where('id', $branch->id)->update(['status' => 'draft']);
        $this->patch("$url/{$archived->id}/restore")->assertSessionHasNoErrors();
        $this->assertTrue($service->usable(41, $branch->id, $active->id));
        $active->update(['is_active' => false]);
        $this->assertFalse($service->usable(41, $branch->id, $active->id));
    }

    public function test_default_deny_and_each_action_needs_its_own_permission(): void
    {
        [$owner, $branch] = $this->staff(41);
        $room = ClinicRoom::factory()->forBranch(41, $branch->id)->create(['is_active' => false]);
        $archived = ClinicRoom::factory()->forBranch(41, $branch->id)->create(['is_active' => false]);
        $archived->delete();
        $url = $this->url($branch);
        $v = Permission::VIEW_CLINIC_ROOMS;

        $matrix = [
            'none' => [[], [403, 403, 403, 403, 403]],
            'create without view' => [[Permission::CREATE_CLINIC_ROOMS, Permission::UPDATE_CLINIC_ROOMS, Permission::ARCHIVE_CLINIC_ROOMS, Permission::RESTORE_CLINIC_ROOMS], [403, 403, 403, 403, 403]],
            'view only' => [[$v], [200, 403, 403, 403, 403]],
            'create only' => [[$v, Permission::CREATE_CLINIC_ROOMS], [200, 303, 403, 403, 403]],
            'update only' => [[$v, Permission::UPDATE_CLINIC_ROOMS], [200, 403, 303, 403, 403]],
            'archive only' => [[$v, Permission::ARCHIVE_CLINIC_ROOMS], [200, 403, 403, 303, 403]],
            'restore only' => [[$v, Permission::RESTORE_CLINIC_ROOMS], [200, 403, 403, 403, 303]],
        ];
        $n = 0;
        foreach ($matrix as $name => [$grants, [$list, $create, $update, $archive, $restore]]) {
            [$user] = $this->staff(41, $grants, $branch);
            $this->actingAs($user);
            $this->getJson($url)->assertStatus($list, "list: $name");
            $this->post($url, $this->input(['code' => 'N'.++$n]))->assertStatus($create, "create: $name");
            $this->put("$url/{$room->id}", ['name' => 'Itch'.$n, 'room_type' => 'OTHER', 'is_active' => false])->assertStatus($update, "update: $name");
            $this->patch("$url/{$room->id}/archive")->assertStatus($archive, "archive: $name");
            if ($archive === 303) {
                $room->restore();
            }
            $this->patch("$url/{$archived->id}/restore")->assertStatus($restore, "restore: $name");
            if ($restore === 303) {
                $archived->refresh()->delete();
            }
        }
        auth()->logout();
        $this->getJson($url)->assertUnauthorized();
        $this->assertNotNull($owner);
    }

    public function test_a_user_without_the_branch_is_denied_and_other_clinics_cannot_read_or_change_rows(): void
    {
        [$staffA, $branchA] = $this->staff(41);
        [$staffB, $branchB] = $this->staff(42);
        $siblingId = DB::table('clinic_branches')->insertGetId(['clinic_id' => 41, 'code' => 'SIB', 'name' => 'Sibling']);
        $sibling = ClinicBranch::query()->findOrFail($siblingId);
        $room = ClinicRoom::factory()->forBranch(41, $branchA->id)->create(['is_active' => false]);
        $siblingRoom = ClinicRoom::factory()->forBranch(41, $siblingId)->create(['is_active' => false]);
        ClinicRoom::factory()->forBranch(42, $branchB->id)->create();

        // Same clinic, but no membership of the sibling branch.
        $this->actingAs($staffA);
        $this->getJson($this->url($sibling))->assertForbidden();
        $this->post($this->url($sibling), $this->input())->assertForbidden();
        $this->put($this->url($sibling, "/{$siblingRoom->id}"), ['name' => 'x', 'room_type' => 'OTHER', 'is_active' => false])->assertForbidden();
        $this->patch($this->url($sibling, "/{$siblingRoom->id}/archive"))->assertForbidden();
        // Own branch URL with a room of another branch of the same clinic.
        $this->put($this->url($branchA, "/{$siblingRoom->id}"), ['name' => 'x', 'room_type' => 'OTHER', 'is_active' => false])->assertNotFound();
        $this->patch($this->url($branchA, "/{$siblingRoom->id}/archive"))->assertNotFound();

        // Another clinic.
        $this->actingAs($staffB);
        $this->getJson($this->url($branchA))->assertForbidden();
        $this->post($this->url($branchA), $this->input())->assertForbidden();
        $this->getJson("/clinics/42/branches/{$branchA->id}/rooms")->assertNotFound();
        $this->put($this->url($branchB, "/{$room->id}"), ['name' => 'x', 'room_type' => 'OTHER', 'is_active' => false])->assertNotFound();
        $this->patch($this->url($branchB, "/{$room->id}/archive"))->assertNotFound();
        $this->getJson($this->url($branchB))->assertOk()->assertJsonCount(1, 'data');

        $this->assertSame(1, ClinicRoom::forBranch(41, $branchA->id)->count());
        $this->assertNull(ClinicRoom::find($room->id)->deleted_at);
    }

    public function test_listing_searches_filters_sorts_and_paginates_inside_one_branch(): void
    {
        [$staff, $branch] = $this->staff(41);
        $otherId = DB::table('clinic_branches')->insertGetId(['clinic_id' => 41, 'code' => 'OTH', 'name' => 'Other']);
        $this->actingAs($staff);
        $url = $this->url($branch);
        foreach (range(1, 12) as $n) {
            ClinicRoom::factory()->forBranch(41, $branch->id)->create([
                'code' => sprintf('RM-%02d', $n), 'name' => sprintf('Room %02d', $n), 'room_type' => $n % 2 ? 'TREATMENT' : 'SURGERY', 'is_active' => $n !== 12,
            ]);
        }
        ClinicRoom::factory()->forBranch(41, $branch->id)->create(['code' => 'PCT', 'name' => 'Pct 100% room']);
        $gone = ClinicRoom::factory()->forBranch(41, $branch->id)->create(['code' => 'GONE', 'is_active' => false]);
        $gone->delete();
        ClinicRoom::factory()->forBranch(41, $otherId)->create(['code' => 'ELSEWHERE']);

        $this->getJson($url.'?per_page=10')->assertJsonPath('total', 13)->assertJsonCount(10, 'data')->assertJsonPath('data.0.code', 'PCT');
        $this->getJson($url.'?per_page=10&page=2')->assertJsonCount(3, 'data');
        $this->getJson($url.'?sort=name&dir=desc&per_page=10')->assertJsonPath('data.0.name', 'Room 12');
        $this->getJson($url.'?room_type=SURGERY')->assertJsonPath('total', 6);
        $this->getJson($url.'?status=inactive')->assertJsonPath('total', 1);
        $this->getJson($url.'?status=archived')->assertJsonPath('total', 1)->assertJsonPath('data.0.code', 'GONE');
        $this->getJson($url.'?q=100%25')->assertJsonPath('total', 1);
        $this->getJson($url.'?q=rm-0')->assertJsonPath('total', 9);
        $this->getJson($url.'?q=ELSEWHERE')->assertJsonPath('total', 0);
        $this->getJson($url.'?sort=deleted_at')->assertUnprocessable();
        $this->getJson($url.'?room_type=LOUNGE')->assertUnprocessable();
        $this->getJson($url)->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_the_page_passes_rooms_filters_abilities_and_the_sidebar_flag(): void
    {
        [$viewer, $branch] = $this->staff(41, [Permission::VIEW_CLINIC_ROOMS]);
        [$manager] = $this->staff(41, self::ALL, $branch);
        ClinicRoom::factory()->forBranch(41, $branch->id)->create(['code' => 'RM-1', 'name' => 'Visible room']);
        $url = $this->url($branch);

        $this->actingAs($viewer)->get($url.'?status=active&q=rm')->assertInertia(fn (Assert $page) => $page
            ->component('clinic/rooms/index')
            ->where('rooms.total', 1)->where('rooms.data.0.code', 'RM-1')
            ->where('filters.q', 'rm')->where('base', $url)
            ->where('roomTypes', config('clinic-rooms.room_types'))
            ->where('abilities', ['create' => false, 'update' => false, 'archive' => false, 'restore' => false])
            ->where('can.clinicRoomsView', true));
        $this->actingAs($manager)->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('abilities', ['create' => true, 'update' => true, 'archive' => true, 'restore' => true]));
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.code', 'RM-1');

        [$nobody] = $this->staff(41, [Permission::CREATE_CLINIC_ROOMS]);
        $this->actingAs($nobody)->get($url)->assertForbidden();
    }

    public function test_failed_audit_rolls_back_every_write(): void
    {
        [$staff, $branch] = $this->staff(41);
        $url = $this->url($branch);
        $this->actingAs($staff)->withoutExceptionHandling();
        DB::unprepared("CREATE TRIGGER fail_room_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action LIKE 'clinic_room.%' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->post($url, $this->input());
            $this->fail('Expected audit failure.');
        } catch (\Throwable) {
            $this->assertDatabaseCount('clinic_rooms', 0);
        }
        $room = ClinicRoom::factory()->forBranch(41, $branch->id)->create(['is_active' => false]);
        foreach ([
            fn () => $this->put("$url/{$room->id}", ['name' => 'Changed', 'room_type' => 'OTHER', 'is_active' => false]),
            fn () => $this->patch("$url/{$room->id}/archive"),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('Expected audit failure.');
            } catch (\Throwable) {
                $this->assertNotSame('Changed', ClinicRoom::find($room->id)->name);
                $this->assertNotSoftDeleted($room);
            }
        }
    }
}
