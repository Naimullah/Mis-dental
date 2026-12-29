<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Laboratory\DentalLaboratory;
use App\Models\Laboratory\LaboratoryCase;
use App\Models\Laboratory\LaboratoryCaseEvent;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Laboratory\LaboratoryCaseEventSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\TestCase;

/** Table 150: the status history of laboratory cases. */
final class LaboratoryCaseEventTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private const ALL = [Permission::VIEW_PATIENTS, Permission::VIEW_SENSITIVE_PATIENT_DATA, Permission::VIEW_LABORATORY_CASES,
        Permission::CREATE_LABORATORY_CASES, Permission::UPDATE_LABORATORY_CASES, Permission::VIEW_LABORATORY_CASE_EVENTS];

    /** @var array<string, int> */
    private array $f;

    private int $lab;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->f = $this->fixture(51);
        $this->lab = DentalLaboratory::factory()->create(['clinic_id' => 51])->id;
        $this->actor = $this->staff($this->f);
        $this->actingAs($this->actor);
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
    private function url(?array $f = null): string
    {
        $f ??= $this->f;

        return "/clinics/{$f['clinic']}/branches/{$f['branch']}/laboratory-cases";
    }

    private function order(string $number = 'LC-1'): LaboratoryCase
    {
        $this->post($this->url(), ['patient_id' => $this->f['patient'], 'case_no' => $number, 'dentist_id' => $this->f['dentist'],
            'laboratory_id' => $this->lab, 'work_type' => 'Crown'])->assertSessionHasNoErrors();

        return LaboratoryCase::where('case_no', $number)->firstOrFail();
    }

    /** @return list<array{0: string|null, 1: string, 2: string|null}> */
    private function history(LaboratoryCase $case): array
    {
        return array_values(LaboratoryCaseEvent::where('case_id', $case->id)->orderBy('id')->get()
            ->map(fn (LaboratoryCaseEvent $event): array => [$event->previous_status?->value, $event->new_status->value, $event->note])->all());
    }

    public function test_each_case_action_appends_one_audited_event_and_editing_appends_none(): void
    {
        $case = $this->order();
        $url = $this->url()."/{$case->id}";
        $this->put($url, ['work_type' => 'Bridge'])->assertSessionHasNoErrors();
        $this->patch($url.'/send', ['note' => 'Ignored outside cancel'])->assertSessionHasNoErrors();
        $this->patch($url.'/receive')->assertSessionHasNoErrors();
        $this->patch($url.'/fit')->assertSessionHasNoErrors();
        $this->post($url.'/remake', ['case_no' => 'LC-1R', 'note' => " Secret crack\nat margin "])->assertSessionHasNoErrors();
        $again = LaboratoryCase::where('case_no', 'LC-1R')->firstOrFail();
        $this->patch($this->url()."/{$again->id}/cancel", ['note' => 'Secret reason'])->assertSessionHasNoErrors();

        $this->assertSame([[null, 'ordered', null], ['ordered', 'sent', null], ['sent', 'received', null], ['received', 'fitted', null]],
            array_slice($this->history($case), 0, 4));
        $remade = $this->history($case)[4];
        $this->assertSame(['fitted', 'remake'], array_slice($remade, 0, 2));
        $this->assertStringContainsString('Secret crack', (string) $remade[2]);
        $this->assertSame([[null, 'ordered', null], ['ordered', 'cancelled', 'Secret reason']], $this->history($again));
        $this->assertSame([$this->actor->id], LaboratoryCaseEvent::distinct()->pluck('actor_user_id')->all());

        $logs = AuditLog::where('entity_type', 'laboratory_case_event')->get();
        $this->assertCount(7, $logs);
        foreach ($logs as $log) {
            $this->assertSame('clinic.laboratory_case_event_created', $log->action);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $this->assertStringNotContainsString('Secret', json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get()], JSON_THROW_ON_ERROR));
    }

    public function test_a_refused_action_and_a_failed_audit_leave_no_event_and_no_change(): void
    {
        $case = $this->order();
        $url = $this->url()."/{$case->id}";
        $this->patch($url.'/fit')->assertSessionHasErrors('status');
        $this->patch($url.'/cancel', ['note' => str_repeat('a', 501)])->assertSessionHasErrors('note');
        $this->assertCount(1, $this->history($case));

        config(['audit.signing_key' => null, 'app.key' => null]);
        try {
            $this->withoutExceptionHandling()->patch($url.'/send');
            $this->fail('The action succeeded without an audit record.');
        } catch (\Throwable) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame('ordered', $case->fresh()?->status->value);
        $this->assertCount(1, $this->history($case));
    }

    public function test_history_is_append_only_and_must_follow_the_case(): void
    {
        $case = $this->order();
        $event = LaboratoryCaseEvent::sole();
        $row = ['clinic_id' => 51, 'case_id' => $case->id, 'new_status' => 'ordered', 'actor_user_id' => $this->actor->id, 'occurred_at' => now()->utc()->toDateTimeString()];
        $table = fn () => DB::table('laboratory_case_events');
        $refused = function (\Closure $write, string $type = QueryException::class): void {
            try {
                $write();
                $this->fail('A forbidden write was accepted.');
            } catch (QueryException|LogicException $exception) {
                $this->assertTrue($exception instanceof $type, $exception::class);
            }
        };
        $refused(fn () => $table()->where('id', $event->id)->update(['note' => 'x']));
        $refused(fn () => $table()->where('id', $event->id)->delete());
        $refused(fn () => DB::statement('INSERT OR REPLACE INTO laboratory_case_events (id, clinic_id, case_id, new_status, actor_user_id, occurred_at) VALUES (?, 51, ?, \'ordered\', ?, ?)',
            [$event->id, $case->id, $this->actor->id, $row['occurred_at']]));
        $refused(fn () => $event->forceFill(['note' => 'x'])->save(), LogicException::class);
        $refused(fn () => $event->delete(), LogicException::class);
        // A second "first" event, a state the case is not in, and a move that does not exist.
        $refused(fn () => $table()->insert($row));
        $refused(fn () => $table()->insert(['previous_status' => 'ordered', 'new_status' => 'sent'] + $row));
        $refused(fn () => $table()->insert(['previous_status' => 'sent'] + $row));
        $refused(fn () => $table()->insert(['clinic_id' => 50] + $row));
        $this->assertDatabaseCount('laboratory_case_events', 1);
    }

    public function test_a_case_from_before_the_history_starts_at_its_next_change(): void
    {
        $case = LaboratoryCase::factory()->create(['clinic_id' => 51, 'branch_id' => $this->f['branch'], 'patient_id' => $this->f['patient'],
            'dentist_id' => $this->f['dentist'], 'laboratory_id' => $this->lab]);
        $this->patch($this->url()."/{$case->id}/cancel")->assertSessionHasNoErrors();
        $this->assertSame([['ordered', 'cancelled', null]], $this->history($case));
    }

    public function test_another_clinic_and_missing_permissions_are_refused_and_notes_stay_private(): void
    {
        $case = $this->order();
        $this->patch($this->url()."/{$case->id}/cancel", ['note' => 'Private reason'])->assertSessionHasNoErrors();
        $history = $this->url()."/{$case->id}/history";
        $this->get($history)->assertInertia(fn (Assert $page) => $page->component('clinic/laboratory-cases/history')
            ->where('events.total', 2)->where('events.data.0.note', 'Private reason')->where('events.data.0.actor', $this->actor->name));
        $this->post($history)->assertMethodNotAllowed();
        $this->delete($history)->assertMethodNotAllowed();

        $g = $this->fixture(52);
        $this->actingAs($this->staff($g));
        $this->get($history)->assertForbidden();
        $this->get($this->url($g)."/{$case->id}/history")->assertNotFound();

        $this->actingAs($this->staff($this->f, array_values(array_diff(self::ALL, [Permission::VIEW_SENSITIVE_PATIENT_DATA]))));
        $this->get($history)->assertInertia(fn (Assert $page) => $page->where('events.total', 2)->missing('events.data.0.note'));
        $open = $this->order('LC-2');
        $this->patch($this->url()."/{$open->id}/cancel", ['note' => 'Not allowed to write'])->assertForbidden();
        $this->assertSame('ordered', $open->fresh()?->status->value);

        foreach ([Permission::VIEW_PATIENTS, Permission::VIEW_LABORATORY_CASES, Permission::VIEW_LABORATORY_CASE_EVENTS] as $missing) {
            $this->actingAs($this->staff($this->f, array_values(array_diff(self::ALL, [$missing]))));
            $this->get($history)->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden')->missing('events'));
        }
    }

    public function test_filters_order_and_pagination_use_branch_days(): void
    {
        DB::table('clinic_branches')->where('id', $this->f['branch'])->update(['time_zone' => 'Asia/Kabul']);
        $case = $this->order();
        $this->travelTo('2030-01-01 20:00:00'); // 2 January in Kabul
        $this->patch($this->url()."/{$case->id}/send")->assertSessionHasNoErrors();
        $history = $this->url()."/{$case->id}/history";
        $count = fn (string $query, int $total) => $this->get($history.$query)->assertInertia(fn (Assert $page) => $page->where('events.total', $total));
        $count('?status=sent', 1);
        $count('?from=2030-01-02&to=2030-01-02', 1);
        $count('?to=2030-01-01', 1);
        $count('?from=2030-01-03', 0);
        $count('?actor='.$this->actor->id, 2);
        $count('?actor=999999', 0);
        $this->get($history)->assertInertia(fn (Assert $page) => $page->where('events.data.0.new_status', 'sent')
            ->where('events.data.0.occurred_at', '2030-01-02 00:30'));
        $this->get($history.'?dir=asc')->assertInertia(fn (Assert $page) => $page->where('events.data.0.new_status', 'ordered'));
        $this->get($history.'?from=2030-01-02&to=2030-01-01')->assertSessionHasErrors('to');
        $this->get($history.'?from=yesterday')->assertSessionHasErrors('from');
        $this->get($history.'?page=2')->assertInertia(fn (Assert $page) => $page->has('events.data', 0)->where('events.last_page', 1));
    }

    public function test_the_demo_seeder_adds_the_order_event_once(): void
    {
        $case = LaboratoryCase::factory()->create(['clinic_id' => 51, 'branch_id' => $this->f['branch'], 'patient_id' => $this->f['patient'],
            'dentist_id' => $this->f['dentist'], 'laboratory_id' => $this->lab, 'case_no' => 'DEMO-CASE']);
        User::factory()->create(['scope' => 'platform']);
        $this->seed(LaboratoryCaseEventSeeder::class);
        $this->seed(LaboratoryCaseEventSeeder::class);
        $this->assertSame([[null, 'ordered', null]], $this->history($case));
    }
}
