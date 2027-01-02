<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Inventory\StockLocation;
use App\Models\Inventory\StockTransfer;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Inventory\StockTransferSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Table 160: stock transfers between locations, seen from either end's branch. */
final class StockTransferTest extends TestCase
{
    use BuildsClinicUiAdmin, BuildsExaminationFixtures, RefreshDatabase;

    private const ALL = [Permission::VIEW_STOCK_TRANSFERS, Permission::CREATE_STOCK_TRANSFERS, Permission::UPDATE_STOCK_TRANSFERS,
        Permission::APPROVE_STOCK_TRANSFERS, Permission::CANCEL_STOCK_TRANSFERS];

    /** @var array{source:int,target:int,third:int} */
    private array $branches;

    /** @var array{source:int,target:int,third:int} */
    private array $places;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->clinicUiAdmin();
        $this->branches = [
            'source' => DB::table('clinic_branches')->where('clinic_id', 50)->value('id'),
            'target' => $this->branch(50, 'TARGET'),
            'third' => $this->branch(50, 'THIRD'),
        ];
        $this->places = array_map(fn (int $branch): int => $this->place(50, $branch), $this->branches);
        $this->actor = $this->staff('source');
        $this->actingAs($this->actor);
    }

    private function branch(int $clinic, string $code): int
    {
        return DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => $code, 'name' => $code, 'is_main_branch' => 0, 'status' => 'active',
            'legal_entity_id' => DB::table('clinic_legal_entities')->where('clinic_id', $clinic)->value('id'), 'time_zone' => 'Asia/Kabul',
            'country_iso2' => 'AF', 'currency_code' => 'AFN', 'default_locale_code' => 'en']);
    }

    private function place(int $clinic, int $branch): int
    {
        return StockLocation::factory()->forBranch($clinic, $branch)->create()->id;
    }

    /** @param list<string> $permissions */
    private function staff(string $branch, array $permissions = self::ALL): User
    {
        $user = User::factory()->create(['scope' => 'clinic']);
        $member = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => 50, 'branch_id' => $this->branches[$branch], 'user_id' => $user->id,
            'starts_at' => now()->subDay()->utc()->toDateTimeString(), 'status' => 'active']);
        $role = DB::table('roles')->insertGetId(['code' => 'tr_'.$user->id, 'name' => 'Stock staff', 'scope' => 'clinic', 'clinic_id' => 50, 'is_system' => false]);
        foreach ($permissions as $code) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => Permission::where('code', $code)->value('id')]);
        }
        DB::table('user_branch_roles')->insert(['membership_id' => $member, 'role_id' => $role, 'assigned_by' => $user->id]);

        return $user;
    }

    private function url(string $branch = 'source', string $path = ''): string
    {
        return "/clinics/50/branches/{$this->branches[$branch]}/stock-transfers$path";
    }

    /** @return array<string,mixed> */
    private function input(array $change = []): array
    {
        return $change + ['transfer_no' => 'TR-1', 'from_location_id' => $this->places['source'], 'to_location_id' => $this->places['target']];
    }

    private function create(array $change = []): StockTransfer
    {
        $this->post($this->url(), $this->input($change))->assertSessionHasNoErrors();

        return StockTransfer::where('clinic_id', 50)->orderByDesc('id')->firstOrFail();
    }

    public function test_create_update_archive_restore_and_cancel_are_audited(): void
    {
        $transfer = $this->create(['transfer_no' => ' TR-1 ']);
        $this->assertSame(['TR-1', 'requested', $this->actor->id, null], [$transfer->transfer_no, $transfer->status->value, $transfer->requested_by, $transfer->approved_by]);
        $path = $this->url(path: '/'.$transfer->id);
        $change = ['from_location_id' => $this->places['third'], 'to_location_id' => $this->places['source']];
        $this->put($path, $change)->assertSessionHasNoErrors();
        $this->put($path, $change)->assertSessionHasNoErrors();
        $this->delete($path)->assertSessionHasNoErrors();
        $this->assertSoftDeleted($transfer);
        $this->get($this->url())->assertInertia(fn (Assert $page) => $page->where('transfers.total', 0));
        $this->get($this->url().'?status=archived')->assertInertia(fn (Assert $page) => $page->where('transfers.total', 1));
        $this->post($path.'/restore')->assertSessionHasNoErrors();
        $this->patch($path.'/cancel')->assertSessionHasNoErrors();

        $logs = AuditLog::where('entity_type', 'stock_transfer')->orderBy('id')->get();
        $this->assertSame(array_map(fn (string $event) => "stock_transfer.$event", ['created', 'updated', 'archived', 'restored', 'cancelled']), $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
            $this->assertDatabaseHas('audit_log_changes', ['audit_log_id' => $log->id]);
        }
        // A cancelled transfer is final.
        $this->put($path, $change)->assertSessionHasErrors('status');
        $this->delete($path)->assertSessionHasErrors('status');
        $this->patch($path.'/cancel')->assertSessionHasErrors('status');
    }

    public function test_bad_input_duplicate_numbers_and_unavailable_approval_are_refused(): void
    {
        $transfer = $this->create();
        $this->post($this->url(), $this->input())->assertSessionHasErrors('transfer_no');
        $this->post($this->url(), $this->input(['transfer_no' => str_repeat('a', 41)]))->assertSessionHasErrors('transfer_no');
        $this->post($this->url(), $this->input(['transfer_no' => 'TR-2', 'to_location_id' => $this->places['source']]))->assertSessionHasErrors('to_location_id');
        // Neither end in this branch.
        $spare = $this->place(50, $this->branches['third']);
        $this->post($this->url(), $this->input(['transfer_no' => 'TR-2', 'from_location_id' => $this->places['third'], 'to_location_id' => $spare]))->assertSessionHasErrors('from_location_id');
        DB::table('stock_locations')->where('id', $spare)->update(['status' => 'inactive']);
        $this->post($this->url(), $this->input(['transfer_no' => 'TR-2', 'to_location_id' => $spare]))->assertSessionHasErrors('to_location_id');
        $this->post($this->url(), $this->input(['transfer_no' => 'TR-2', 'status' => 'shipped', 'approved_by' => 1]))->assertSessionHasErrors(['status', 'approved_by']);
        $this->patch($this->url(path: "/{$transfer->id}/approve"))->assertSessionHasErrors('status');
        $this->assertSame(1, StockTransfer::count());
        $this->assertSame('requested', $transfer->fresh()->status->value);
    }

    public function test_each_end_sees_it_and_only_the_source_may_approve(): void
    {
        $transfer = $this->create();
        $target = $this->staff('target');
        $this->actingAs($target)->get($this->url('target'))->assertInertia(fn (Assert $page) => $page
            ->component('clinic/stock-transfers/index')->where('transfers.data.0.outgoing', false)->where('clinicContext.stockTransfers', true));
        $this->get($this->url('target').'?direction=out')->assertInertia(fn (Assert $page) => $page->where('transfers.total', 0));
        $this->patch($this->url('target', "/{$transfer->id}/approve"))->assertForbidden();
        $this->patch($this->url('target', "/{$transfer->id}/ship"))->assertForbidden();
        $this->post($this->url('target', "/{$transfer->id}/items"), ['item_id' => 1, 'quantity_base' => '1'])->assertForbidden();
        $this->actingAs($this->actor)->patch($this->url('source', "/{$transfer->id}/receive"))->assertForbidden();
        // A branch that holds neither end sees nothing and reaches nothing.
        $third = $this->staff('third');
        $this->actingAs($third)->get($this->url('third'))->assertInertia(fn (Assert $page) => $page->where('transfers.total', 0));
        $this->patch($this->url('third', "/{$transfer->id}/cancel"))->assertNotFound();
        $this->get($this->url())->assertForbidden();
        $this->actingAs($target)->patch($this->url('target', "/{$transfer->id}/cancel"))->assertSessionHasNoErrors();
    }

    public function test_each_permission_is_needed(): void
    {
        $transfer = $this->create();
        $this->actingAs($this->staff('source', [Permission::VIEW_STOCK_TRANSFERS]));
        $this->get($this->url())->assertOk()->assertInertia(fn (Assert $page) => $page->where('locations', [])->where('abilities.create', false));
        $path = $this->url(path: '/'.$transfer->id);
        $this->post($this->url(), $this->input(['transfer_no' => 'TR-2']))->assertForbidden();
        $this->put($path, $this->input())->assertForbidden();
        $this->patch($path.'/approve')->assertForbidden();
        $this->patch($path.'/cancel')->assertForbidden();
        $this->delete($path)->assertForbidden();
        $this->actingAs($this->staff('source', []))->get($this->url())->assertForbidden();
    }

    public function test_another_clinic_cannot_link_read_or_change(): void
    {
        $this->fixture(51, branchCode: 'ELSE');
        $foreignBranch = DB::table('clinic_branches')->where('clinic_id', 51)->value('id');
        $foreign = $this->place(51, $foreignBranch);
        $this->post($this->url(), $this->input(['to_location_id' => $foreign]))->assertSessionHasErrors('to_location_id');
        $this->get("/clinics/51/branches/$foreignBranch/stock-transfers")->assertForbidden();
        $this->post("/clinics/51/branches/$foreignBranch/stock-transfers", $this->input())->assertForbidden();
        $this->assertSame(0, StockTransfer::count());
    }

    public function test_search_filter_sort_and_pages(): void
    {
        foreach (range(1, 26) as $n) {
            StockTransfer::factory()->create(['clinic_id' => 50, 'requested_by' => $this->actor->id, 'transfer_no' => sprintf('TR-%02d', $n),
                'from_location_id' => $this->places['source'], 'to_location_id' => $this->places['target']]);
        }
        $this->get($this->url())->assertInertia(fn (Assert $page) => $page->has('transfers.data', 25)->where('transfers.data.0.transfer_no', 'TR-26'));
        $this->get($this->url().'?sort=transfer_no&dir=asc')->assertInertia(fn (Assert $page) => $page->where('transfers.data.0.transfer_no', 'TR-01'));
        $this->get($this->url().'?q=tr-07')->assertInertia(fn (Assert $page) => $page->where('transfers.total', 1));
        $this->get($this->url().'?status=cancelled')->assertInertia(fn (Assert $page) => $page->where('transfers.total', 0));
        $this->get($this->url().'?direction=in')->assertInertia(fn (Assert $page) => $page->where('transfers.total', 0));
    }

    public function test_a_location_on_an_open_transfer_cannot_be_deactivated(): void
    {
        $transfer = $this->create();
        $manager = $this->staff('source', [Permission::VIEW_STOCK_LOCATIONS, Permission::UPDATE_STOCK_LOCATIONS]);
        $url = "/clinics/50/branches/{$this->branches['source']}/stock-locations/{$this->places['source']}/deactivate";
        $this->actingAs($manager)->patch($url)->assertSessionHasErrors('status');
        $this->actingAs($this->actor)->patch($this->url(path: "/{$transfer->id}/cancel"))->assertSessionHasNoErrors();
        $this->actingAs($manager)->patch($url)->assertSessionHasNoErrors();
    }

    public function test_the_database_guards_the_rows(): void
    {
        $transfer = $this->create();
        $row = ['clinic_id' => 50, 'transfer_no' => 'TR-9', 'from_location_id' => $this->places['source'],
            'to_location_id' => $this->places['target'], 'requested_by' => $this->actor->id];
        $table = fn () => DB::table('stock_transfers');
        foreach ([
            fn () => $table()->insert([...$row, 'to_location_id' => $row['from_location_id']]),
            fn () => $table()->insert([...$row, 'status' => 'approved', 'approved_by' => $this->actor->id]),
            fn () => $table()->insert([...$row, 'clinic_id' => 51]),
            fn () => $table()->insert([...$row, 'transfer_no' => 'TR-1']),
            fn () => $table()->update(['status' => 'approved', 'approved_by' => $this->actor->id]),
            fn () => $table()->update(['shipped_at' => now()]),
            fn () => $table()->update(['transfer_no' => 'TR-8']),
            fn () => $table()->delete(),
        ] as $i => $write) {
            try {
                $write();
                $this->fail("Write $i was allowed.");
            } catch (QueryException) {
                $this->assertSame([1, 'requested', $transfer->transfer_no], [$table()->count(), $table()->value('status'), $table()->value('transfer_no')]);
            }
        }
    }

    public function test_the_demo_seeder_adds_one_request(): void
    {
        $this->seed(StockTransferSeeder::class);
        $this->seed(StockTransferSeeder::class);
        $this->assertSame(1, StockTransfer::count());
    }
}
