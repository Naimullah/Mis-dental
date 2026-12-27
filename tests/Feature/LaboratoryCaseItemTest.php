<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Laboratory\DentalLaboratory;
use App\Models\Laboratory\LaboratoryCase;
use App\Models\Laboratory\LaboratoryCaseItem;
use App\Models\Laboratory\LaboratoryService;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Laboratory\LaboratoryCaseItemSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Table 149: the lines of a laboratory case. */
final class LaboratoryCaseItemTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private const ALL = [Permission::VIEW_PATIENTS, Permission::VIEW_LABORATORY_CASES, Permission::CREATE_LABORATORY_CASES,
        Permission::UPDATE_LABORATORY_CASES, Permission::VIEW_LABORATORY_CASE_ITEMS, Permission::CREATE_LABORATORY_CASE_ITEMS,
        Permission::UPDATE_LABORATORY_CASE_ITEMS];

    /** @var array<string, int> */
    private array $f;

    private LaboratoryCase $case;

    private int $service;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->f = $this->fixture(51);
        foreach (['AFN' => 2, 'KWD' => 3, 'JPY' => 0, 'PKR' => 2] as $code => $decimals) {
            DB::table('currencies')->insertOrIgnore(['code' => $code, 'english_name' => $code, 'minor_units' => $decimals, 'is_active' => true]);
            DB::table('currencies')->where('code', $code)->update(['minor_units' => $decimals, 'is_active' => $code !== 'PKR']);
        }
        $this->case = $this->makeCase($this->f, 'LC-1');
        $this->service = $this->makeService($this->case->laboratory_id, 'CROWN');
        $this->actor = $this->staff($this->f);
        $this->actingAs($this->actor);
    }

    /** @param array<string, int> $f */
    private function makeCase(array $f, string $number): LaboratoryCase
    {
        return LaboratoryCase::factory()->create(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $f['patient'],
            'dentist_id' => $f['dentist'], 'case_no' => $number,
            'laboratory_id' => DentalLaboratory::factory()->create(['clinic_id' => $f['clinic']])->id]);
    }

    private function makeService(int $laboratory, string $code, int $clinic = 51): int
    {
        return LaboratoryService::factory()->create(['clinic_id' => $clinic, 'laboratory_id' => $laboratory, 'code' => $code,
            'name' => 'Service '.$code, 'default_price' => '1500.50'])->id;
    }

    /**
     * @param  array<string, int>  $f
     * @param  list<string>  $permissions
     */
    private function staff(array $f, array $permissions = self::ALL): User
    {
        $user = User::factory()->create(['scope' => 'clinic']);
        $member = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'user_id' => $user->id,
            'starts_at' => now()->subDay()->utc()->toDateTimeString(), 'status' => 'active']);
        $role = DB::table('roles')->insertGetId(['code' => 'lab_'.$user->id, 'name' => 'Lab staff', 'scope' => 'clinic', 'clinic_id' => $f['clinic'], 'is_system' => false]);
        foreach ($permissions as $code) {
            $permission = Permission::where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        }
        DB::table('user_branch_roles')->insert(['membership_id' => $member, 'role_id' => $role, 'assigned_by' => $f['user']]);

        return $user;
    }

    /** @param array<string, int>|null $f */
    private function url(?LaboratoryCase $case = null, ?array $f = null): string
    {
        $f ??= $this->f;

        return "/clinics/{$f['clinic']}/branches/{$f['branch']}/laboratory-cases/".($case ?? $this->case)->id.'/items';
    }

    /**
     * @param  array<string, mixed>  $change
     * @return array<string, mixed>
     */
    private function input(array $change = []): array
    {
        return $change + ['lab_service_id' => $this->service, 'quantity' => '2', 'quoted_unit_cost' => '1500.50', 'currency_code' => 'AFN'];
    }

    /** @param array<string, mixed> $change */
    private function add(array $change = []): LaboratoryCaseItem
    {
        $this->post($this->url(), $this->input($change))->assertRedirect()->assertSessionHasNoErrors();

        return LaboratoryCaseItem::orderByDesc('id')->firstOrFail();
    }

    private function moveCase(string $to): void
    {
        $now = now()->utc()->format('Y-m-d H:i:s');
        $this->case->forceFill(['status' => $to] + match ($to) {
            'sent' => ['sent_at' => $now], 'received' => ['received_at' => $now], default => [],
        })->save();
    }

    public function test_a_line_is_added_edited_removed_and_restored_with_an_audit_that_never_holds_the_description(): void
    {
        $item = $this->add(['description' => "Secret shade\nsecond line"]);
        $this->assertSame(['2.0000', '1500.5000', 'AFN'], [$item->quantity, $item->quoted_unit_cost, $item->currency_code]);
        $url = $this->url().'/'.$item->id;
        $this->put($url, ['quantity' => '3', 'description' => 'Secret again'])->assertSessionHasNoErrors();
        $this->delete($url)->assertSessionHasNoErrors();
        $this->assertSoftDeleted('laboratory_case_items', ['id' => $item->id]);
        $this->put($url, ['quantity' => '4'])->assertNotFound();
        $this->post($url.'/restore')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('laboratory_case_items', ['id' => $item->id, 'quantity' => 3, 'deleted_at' => null]);

        $this->assertEqualsCanonicalizing(array_map(fn ($event) => 'clinic.laboratory_case_item_'.$event,
            ['created', 'updated', 'removed', 'restored']), AuditLog::where('entity_type', 'laboratory_case_item')->pluck('action')->all());
        $this->assertStringNotContainsString('Secret', json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get()], JSON_THROW_ON_ERROR));
        foreach (AuditLog::where('entity_type', 'laboratory_case_item')->get() as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
    }

    public function test_unit_cost_follows_the_currency_and_line_totals_round_half_up_per_currency(): void
    {
        $this->post($this->url(), $this->input(['quoted_unit_cost' => '10.005']))->assertSessionHasErrors('quoted_unit_cost');
        $this->post($this->url(), $this->input(['quoted_unit_cost' => '10.5', 'currency_code' => 'JPY']))->assertSessionHasErrors('quoted_unit_cost');
        $this->post($this->url(), $this->input(['currency_code' => 'PKR']))->assertSessionHasErrors('currency_code');
        foreach (['0', '-1', '1.00001', '1000000', 'x'] as $quantity) {
            $this->post($this->url(), $this->input(['quantity' => $quantity]))->assertSessionHasErrors('quantity');
        }
        $this->post($this->url(), $this->input(['quoted_unit_cost' => '-1']))->assertSessionHasErrors('quoted_unit_cost');
        $this->assertDatabaseCount('laboratory_case_items', 0);

        $this->add(['quantity' => '0.5', 'quoted_unit_cost' => '0.01']);
        $this->add(['quantity' => '0.5', 'quoted_unit_cost' => '0.01']);
        $this->add(['quantity' => '1.5', 'quoted_unit_cost' => '1.005', 'currency_code' => 'KWD']);
        $removed = $this->add(['quoted_unit_cost' => '500', 'currency_code' => 'JPY']);
        $this->delete($this->url().'/'.$removed->id)->assertSessionHasNoErrors();
        $this->get($this->url())->assertInertia(fn (Assert $page) => $page->component('clinic/laboratory-cases/items')
            ->where('items.total', 3)->where('items.data.0.total', '0.01')->where('items.data.2.total', '1.508')
            ->where('totals', [['currency_code' => 'AFN', 'total' => '0.02'], ['currency_code' => 'KWD', 'total' => '1.508']]));
    }

    public function test_the_service_must_be_an_active_one_of_the_cases_laboratory_and_clinic(): void
    {
        $otherLab = DentalLaboratory::factory()->create(['clinic_id' => 51])->id;
        $foreignLab = $this->makeService($otherLab, 'OTHER');
        $g = $this->fixture(52);
        $theirCase = $this->makeCase($g, 'LC-52');
        $theirs = $this->makeService($theirCase->laboratory_id, 'THEIRS', 52);
        $inactive = $this->makeService($this->case->laboratory_id, 'OFF');
        DB::table('laboratory_service_catalog')->where('id', $inactive)->update(['is_active' => false]);
        foreach ([$foreignLab, $theirs, $inactive, 999999] as $service) {
            $this->post($this->url(), $this->input(['lab_service_id' => $service]))->assertSessionHasErrors('lab_service_id');
        }
        $this->post($this->url(), $this->input(['case_id' => $theirCase->id, 'clinic_id' => 52]))->assertSessionHasErrors(['case_id', 'clinic_id']);

        // A service retired after it was chosen stays on the line.
        $item = $this->add();
        DB::table('laboratory_service_catalog')->where('id', $this->service)->update(['is_active' => false]);
        $this->put($this->url().'/'.$item->id, ['quantity' => '5'])->assertSessionHasNoErrors();
        $this->put($this->url().'/'.$item->id, ['lab_service_id' => $inactive])->assertSessionHasErrors('lab_service_id');
    }

    public function test_lines_follow_the_case_status_and_a_closed_patient(): void
    {
        $item = $this->add();
        $url = $this->url().'/'.$item->id;
        $this->moveCase('sent');
        foreach (['sent', 'received'] as $status) {
            if ($status === 'received') {
                $this->moveCase('received');
            }
            $this->post($this->url(), $this->input())->assertSessionHasErrors('status');
            $this->delete($url)->assertSessionHasErrors('status');
            $this->put($url, ['quantity' => '9'])->assertSessionHasErrors('status');
            $this->put($url, ['quoted_unit_cost' => $status === 'sent' ? '1600' : '1700'])->assertSessionHasNoErrors();
            $this->get($this->url())->assertInertia(fn (Assert $page) => $page->where('editable', 'cost'));
        }
        $this->moveCase('fitted');
        $this->put($url, ['quoted_unit_cost' => '1'])->assertSessionHasErrors('status');
        $this->get($this->url())->assertInertia(fn (Assert $page) => $page->where('editable', null));

        $open = $this->makeCase($this->f, 'LC-2');
        DB::table('patients')->where('id', $this->f['patient'])->update(['status' => 'deceased']);
        $service = $this->makeService($open->laboratory_id, 'TWO');
        $this->post($this->url($open), $this->input(['lab_service_id' => $service]))->assertSessionHasErrors('status');
    }

    public function test_a_case_with_lines_keeps_its_laboratory_and_a_stale_line_cannot_return(): void
    {
        $item = $this->add();
        $case = "/clinics/51/branches/{$this->f['branch']}/laboratory-cases/{$this->case->id}";
        $other = DentalLaboratory::factory()->create(['clinic_id' => 51])->id;
        $this->put($case, ['laboratory_id' => $other])->assertSessionHasErrors('laboratory_id');
        $this->delete($this->url().'/'.$item->id)->assertSessionHasNoErrors();
        $this->put($case, ['laboratory_id' => $other])->assertSessionHasNoErrors();
        $this->post($this->url()."/{$item->id}/restore")->assertSessionHasErrors('status');
        $this->get($this->url().'?show=removed')->assertInertia(fn (Assert $page) => $page->where('items.data.0.restorable', false));
    }

    public function test_another_clinic_and_a_user_without_the_permission_get_nothing(): void
    {
        $item = $this->add();
        $g = $this->fixture(52);
        $theirCase = $this->makeCase($g, 'LC-52');
        $this->actingAs($this->staff($g));
        $this->get($this->url())->assertForbidden();
        $this->put($this->url().'/'.$item->id, ['quantity' => '9'])->assertForbidden();
        // Their own branch in the path does not open our case or line.
        $this->get($this->url(null, $g))->assertNotFound();
        $this->put($this->url($theirCase, $g).'/'.$item->id, ['quantity' => '9'])->assertNotFound();
        $this->delete($this->url($theirCase, $g).'/'.$item->id)->assertNotFound();

        $this->actingAs($this->staff($this->f, [Permission::VIEW_PATIENTS, Permission::VIEW_LABORATORY_CASES, Permission::VIEW_LABORATORY_CASE_ITEMS]));
        $this->get($this->url())->assertOk()->assertInertia(fn (Assert $page) => $page->where('abilities.create', false)->where('abilities.update', false));
        $this->post($this->url(), $this->input())->assertForbidden();
        $this->put($this->url().'/'.$item->id, ['quantity' => '9'])->assertForbidden();
        $this->delete($this->url().'/'.$item->id)->assertForbidden();
        $this->post($this->url()."/{$item->id}/restore")->assertForbidden();

        foreach ([Permission::VIEW_PATIENTS, Permission::VIEW_LABORATORY_CASES, Permission::VIEW_LABORATORY_CASE_ITEMS] as $missing) {
            $this->actingAs($this->staff($this->f, array_values(array_diff(self::ALL, [$missing]))));
            $this->get($this->url())->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden')->missing('items'));
        }
        $this->assertDatabaseHas('laboratory_case_items', ['id' => $item->id, 'quantity' => 2, 'deleted_at' => null]);
    }

    public function test_search_and_pagination_stay_within_the_case(): void
    {
        foreach (range(1, 26) as $i) {
            LaboratoryCaseItem::factory()->create(['clinic_id' => 51, 'case_id' => $this->case->id, 'lab_service_id' => $this->service,
                'description' => $i === 26 ? 'Upper left 100% match' : "Line {$i}"]);
        }
        $this->get($this->url())->assertInertia(fn (Assert $page) => $page->where('items.total', 26)->has('items.data', 25));
        $this->get($this->url().'?page=2')->assertInertia(fn (Assert $page) => $page->has('items.data', 1));
        $this->get($this->url().'?q=100%25')->assertInertia(fn (Assert $page) => $page->where('items.total', 1));
        $this->get($this->url().'?q=crown')->assertInertia(fn (Assert $page) => $page->where('items.total', 26));
    }

    public function test_the_database_guards_the_rules_and_the_seeder_is_opt_in(): void
    {
        $item = LaboratoryCaseItem::factory()->create(['clinic_id' => 51, 'case_id' => $this->case->id, 'lab_service_id' => $this->service]);
        $row = ['clinic_id' => 51, 'case_id' => $this->case->id, 'lab_service_id' => $this->service, 'quantity' => 1,
            'quoted_unit_cost' => 1, 'currency_code' => 'AFN'];
        $foreign = $this->makeService(DentalLaboratory::factory()->create(['clinic_id' => 51])->id, 'OTHER');
        $refused = function (\Closure $write): void {
            try {
                $write();
                $this->fail('The database accepted a forbidden write.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        };
        $table = fn () => DB::table('laboratory_case_items');
        $refused(fn () => $table()->insert(['lab_service_id' => $foreign] + $row));
        $refused(fn () => $table()->insert(['quantity' => 0] + $row));
        $refused(fn () => $table()->insert(['quoted_unit_cost' => 'ten'] + $row));
        $refused(fn () => $table()->where('id', $item->id)->update(['lab_service_id' => $foreign]));
        $refused(fn () => $table()->where('id', $item->id)->delete());
        $refused(fn () => DB::statement('INSERT OR REPLACE INTO laboratory_case_items (id, clinic_id, case_id, lab_service_id, quantity, quoted_unit_cost, currency_code) VALUES (?, 51, ?, ?, 9, 9, \'AFN\')',
            [$item->id, $this->case->id, $this->service]));
        $refused(fn () => DB::table('laboratory_cases')->where('id', $this->case->id)
            ->update(['laboratory_id' => DB::table('laboratory_service_catalog')->where('id', $foreign)->value('laboratory_id')]));
        $this->moveCase('sent');
        $refused(fn () => $table()->insert($row));
        $refused(fn () => $table()->where('id', $item->id)->update(['quantity' => 2]));
        $table()->where('id', $item->id)->update(['quoted_unit_cost' => 2]);
        $this->moveCase('received');
        $this->moveCase('fitted');
        $refused(fn () => $table()->where('id', $item->id)->update(['quoted_unit_cost' => 3]));

        $demo = $this->makeCase($this->f, 'DEMO-CASE');
        $this->makeService($demo->laboratory_id, 'DEMO-CROWN');
        $this->seed(LaboratoryCaseItemSeeder::class);
        $this->seed(LaboratoryCaseItemSeeder::class);
        $this->assertSame(1, LaboratoryCaseItem::where('case_id', $demo->id)->count());
    }
}
