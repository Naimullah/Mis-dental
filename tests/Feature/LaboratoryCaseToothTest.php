<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Laboratory\DentalLaboratory;
use App\Models\Laboratory\LaboratoryCase;
use App\Models\Laboratory\LaboratoryCaseTooth;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Laboratory\LaboratoryCaseToothSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\TestCase;

/** Table 152: the teeth of a laboratory case. */
final class LaboratoryCaseToothTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private const CASES = [Permission::VIEW_PATIENTS, Permission::VIEW_LABORATORY_CASES,
        Permission::CREATE_LABORATORY_CASES, Permission::UPDATE_LABORATORY_CASES];

    private const TEETH = [Permission::VIEW_LABORATORY_CASE_TEETH, Permission::CREATE_LABORATORY_CASE_TEETH,
        Permission::UPDATE_LABORATORY_CASE_TEETH];

    /** @var array<string, int> */
    private array $f;

    private int $lab;

    private User $actor;

    /** @var list<int> */
    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->f = $this->fixture(51);
        $this->lab = DentalLaboratory::factory()->create(['clinic_id' => 51])->id;
        $this->actor = $this->staff([...self::CASES, ...self::TEETH]);
        $this->actingAs($this->actor);
        $this->t = array_values(DB::table('teeth')->orderBy('id')->limit(3)->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    /** @param list<string> $permissions */
    private function staff(array $permissions): User
    {
        $user = User::factory()->create(['scope' => 'clinic']);
        $member = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => $this->f['clinic'], 'branch_id' => $this->f['branch'],
            'user_id' => $user->id, 'starts_at' => now()->subDay()->utc()->toDateTimeString(), 'status' => 'active']);
        $role = DB::table('roles')->insertGetId(['code' => 'lab_'.$user->id, 'name' => 'Lab staff', 'scope' => 'clinic',
            'clinic_id' => $this->f['clinic'], 'is_system' => false]);
        foreach ($permissions as $code) {
            $permission = Permission::where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        }
        DB::table('user_branch_roles')->insert(['membership_id' => $member, 'role_id' => $role, 'assigned_by' => $this->f['user']]);

        return $user;
    }

    private function url(string $rest = ''): string
    {
        return "/clinics/{$this->f['clinic']}/branches/{$this->f['branch']}/laboratory-cases".$rest;
    }

    /**
     * @param  array<string, mixed>  $change
     * @return array<string, mixed>
     */
    private function input(array $change = []): array
    {
        return $change + ['patient_id' => $this->f['patient'], 'case_no' => 'LC-1', 'dentist_id' => $this->f['dentist'],
            'laboratory_id' => $this->lab, 'work_type' => 'Bridge'];
    }

    /** @param list<int> $teeth */
    private function order(array $teeth): LaboratoryCase
    {
        $this->post($this->url(), $this->input(['tooth_ids' => $teeth]))->assertRedirect()->assertSessionHasNoErrors();

        return LaboratoryCase::orderByDesc('id')->firstOrFail();
    }

    /** @return list<int> */
    private function current(LaboratoryCase $case): array
    {
        return array_values(LaboratoryCaseTooth::query()->current()->where('case_id', $case->id)->orderBy('tooth_id')->get()->map(fn (LaboratoryCaseTooth $link) => $link->tooth_id)->all());
    }

    /** @return list<string> */
    private function events(): array
    {
        return array_values(AuditLog::where('entity_type', 'laboratory_case_tooth')->orderBy('id')->get()
            ->map(fn (AuditLog $log) => str_replace('clinic.laboratory_case_tooth_', '', (string) $log->action))->all());
    }

    public function test_a_case_takes_several_teeth_and_each_change_is_audited_by_id_only(): void
    {
        [$a, $b, $c] = $this->t;
        $case = $this->order([$a, $b]);
        $this->assertSame([$a, $b], $this->current($case));
        $this->assertDatabaseHas('laboratory_case_teeth', ['case_id' => $case->id, 'tooth_id' => $a, 'clinic_id' => 51, 'deleted_at' => null]);

        // Teeth alone change the case, then a removed tooth is put back.
        $this->put($this->url("/{$case->id}"), ['tooth_ids' => [$b, $c]])->assertSessionHasNoErrors();
        $this->assertSame([$b, $c], $this->current($case));
        $this->assertDatabaseCount('laboratory_case_teeth', 3);
        $this->put($this->url("/{$case->id}"), ['tooth_ids' => [$a, $b, $c]])->assertSessionHasNoErrors();
        $this->put($this->url("/{$case->id}"), ['tooth_ids' => [$c, $b, $a]])->assertSessionHasNoErrors();
        $this->assertSame([$a, $b, $c], $this->current($case));
        $this->assertSame(['added', 'added', 'removed', 'added', 'restored'], $this->events());
        foreach (AuditLog::where('entity_type', 'laboratory_case_tooth')->get() as $log) {
            $this->assertSame([$this->actor->id, 51, $case->id], [(int) $log->actor_id, $log->clinic_id, (int) $log->entity_id]);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }

        // An empty list removes them all; a request without the field leaves them alone.
        $this->put($this->url("/{$case->id}"), ['work_type' => 'Crown'])->assertSessionHasNoErrors();
        $this->assertCount(3, $this->current($case));
        $this->put($this->url("/{$case->id}"), ['tooth_ids' => []])->assertSessionHasNoErrors();
        $this->assertSame([], $this->current($case));
        $this->assertDatabaseCount('laboratory_case_teeth', 3);
    }

    public function test_the_list_shows_teeth_in_the_clinics_numbering_only_with_permission(): void
    {
        $case = $this->order([$this->t[0]]);
        $this->get($this->url())->assertInertia(fn (Assert $page) => $page->has('teeth', 52)
            ->where('cases.data.0.tooth_ids', [$this->t[0]])->where('abilities.teeth', true)
            ->where('abilities.addTeeth', true)->where('abilities.removeTeeth', true));

        $this->actingAs($this->staff(self::CASES));
        $this->get($this->url())->assertInertia(fn (Assert $page) => $page->where('teeth', [])
            ->missing('cases.data.0.tooth_ids')->where('abilities.teeth', false));
        $this->put($this->url("/{$case->id}"), ['tooth_ids' => []])->assertForbidden();
        $this->post($this->url(), $this->input(['case_no' => 'LC-2', 'tooth_ids' => [$this->t[1]]]))->assertForbidden();
        $this->assertDatabaseCount('laboratory_cases', 1);
    }

    public function test_adding_and_removing_need_their_own_permissions(): void
    {
        [$a, $b] = $this->t;
        $case = $this->order([$a]);
        [$view, $create, $update] = self::TEETH;

        $this->actingAs($this->staff([...self::CASES, $view, $create]));
        $this->put($this->url("/{$case->id}"), ['tooth_ids' => []])->assertForbidden();
        $this->put($this->url("/{$case->id}"), ['tooth_ids' => [$a, $b]])->assertSessionHasNoErrors();

        $this->actingAs($this->staff([...self::CASES, $view, $update]));
        $this->put($this->url("/{$case->id}"), ['tooth_ids' => [$a, $b, $this->t[2]]])->assertForbidden();
        $this->put($this->url("/{$case->id}"), ['tooth_ids' => [$a]])->assertSessionHasNoErrors();
        $this->put($this->url("/{$case->id}"), ['tooth_ids' => [$a, $b]])->assertSessionHasNoErrors();
        $this->assertSame([$a, $b], $this->current($case));
    }

    public function test_bad_teeth_and_another_clinic_are_refused(): void
    {
        foreach ([[9999], [$this->t[0], $this->t[0]], [0], ['x']] as $teeth) {
            $this->post($this->url(), $this->input(['tooth_ids' => $teeth]))->assertSessionHasErrors();
        }
        $this->assertDatabaseCount('laboratory_cases', 0);
        $this->assertDatabaseCount('laboratory_case_teeth', 0);

        $case = $this->order([$this->t[0]]);
        $this->ensureClinic(52);
        $this->assertRefused(fn () => DB::table('laboratory_case_teeth')->insert(['case_id' => $case->id, 'tooth_id' => $this->t[1], 'clinic_id' => 52]));
        $this->put("/clinics/52/branches/{$this->f['branch']}/laboratory-cases/{$case->id}", ['tooth_ids' => []])->assertNotFound();
        $this->assertSame([$this->t[0]], $this->current($case));
    }

    public function test_teeth_freeze_once_the_case_is_sent_and_a_remake_copies_them(): void
    {
        [$a, $b] = $this->t;
        $case = $this->order([$a, $b]);
        $this->put($this->url("/{$case->id}"), ['tooth_ids' => [$a]])->assertSessionHasNoErrors();
        $this->patch($this->url("/{$case->id}/send"))->assertSessionHasNoErrors();
        $this->put($this->url("/{$case->id}"), ['tooth_ids' => [$a, $b]])->assertSessionHasErrors('status');
        $this->put($this->url("/{$case->id}"), ['tooth_ids' => [$a]])->assertSessionHasNoErrors();
        $this->assertRefused(fn () => DB::table('laboratory_case_teeth')->where('tooth_id', $b)->update(['deleted_at' => null]));
        $this->assertRefused(fn () => DB::table('laboratory_case_teeth')->insert(['case_id' => $case->id, 'tooth_id' => $this->t[2], 'clinic_id' => 51]));

        $this->patch($this->url("/{$case->id}/receive"))->assertSessionHasNoErrors();
        $this->post($this->url("/{$case->id}/remake"), ['case_no' => 'LC-1R'])->assertSessionHasNoErrors();
        $remake = LaboratoryCase::where('case_no', 'LC-1R')->sole();
        // Only the current teeth are copied, and the original keeps its own.
        $this->assertSame([$a], $this->current($remake));
        $this->assertSame([$a], $this->current($case));

        // A closed patient's case takes no changes.
        DB::table('patients')->where('id', $this->f['patient'])->update(['status' => 'deceased']);
        $this->put($this->url("/{$remake->id}"), ['tooth_ids' => [$b]])->assertSessionHasErrors();
        $this->assertSame([$a], $this->current($remake));
    }

    public function test_the_database_guards_links_and_a_failed_audit_changes_nothing(): void
    {
        [$a, $b] = $this->t;
        $case = $this->order([$a]);
        $row = (array) DB::table('laboratory_case_teeth')->first();
        $table = fn () => DB::table('laboratory_case_teeth');
        foreach (['tooth_id' => $b, 'case_id' => 9999, 'clinic_id' => 9999] as $column => $value) {
            $this->assertRefused(fn () => $table()->update([$column => $value]));
        }
        $this->assertRefused(fn () => $table()->delete());
        $this->assertRefused(fn () => DB::statement('INSERT OR REPLACE INTO laboratory_case_teeth (case_id, tooth_id, clinic_id) VALUES (?, ?, 51)', [$case->id, $a]));
        $this->assertRefused(fn () => $table()->insert(['case_id' => $case->id, 'tooth_id' => $b, 'clinic_id' => 51, 'deleted_at' => now()]));
        $this->assertEquals($row, (array) $table()->first());
        try {
            LaboratoryCaseTooth::query()->firstOrFail()->delete();
            $this->fail('The model deleted a link.');
        } catch (LogicException) {
            $this->assertDatabaseCount('laboratory_case_teeth', 1);
        }

        DB::unprepared("CREATE TRIGGER stop_tooth_audit BEFORE INSERT ON audit_logs WHEN NEW.entity_type = 'laboratory_case_tooth' BEGIN SELECT RAISE(ABORT, 'test'); END");
        $this->put($this->url("/{$case->id}"), ['work_type' => 'Changed', 'tooth_ids' => [$b]])->assertServerError();
        $this->assertSame([$a], $this->current($case));
        $this->assertSame('Bridge', $case->fresh()?->work_type);
    }

    public function test_the_demo_seeder_is_idempotent(): void
    {
        $case = LaboratoryCase::factory()->create(['clinic_id' => 51, 'branch_id' => $this->f['branch'], 'patient_id' => $this->f['patient'],
            'dentist_id' => $this->f['dentist'], 'laboratory_id' => $this->lab, 'case_no' => 'DEMO-CASE']);
        $this->seed(LaboratoryCaseToothSeeder::class);
        $this->seed(LaboratoryCaseToothSeeder::class);
        $this->assertCount(2, $this->current($case));
        $this->assertDatabaseCount('laboratory_case_teeth', 2);
    }

    private function assertRefused(callable $write): void
    {
        try {
            $write();
            $this->fail('The database accepted an invalid write.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}
