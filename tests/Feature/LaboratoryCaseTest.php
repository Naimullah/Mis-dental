<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Diagnoses\Diagnosis;
use App\Models\Laboratory\DentalLaboratory;
use App\Models\Laboratory\LaboratoryCase;
use App\Models\Permissions\Permission;
use App\Models\TreatmentPlans\TreatmentPlan;
use App\Models\TreatmentPlans\TreatmentPlanItem;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\DiagnosisCodes\DiagnosisCodeSeeder;
use Database\Seeders\Laboratory\LaboratoryCaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** Table 148: laboratory cases of one branch. */
final class LaboratoryCaseTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private const ALL = [Permission::VIEW_PATIENTS, Permission::VIEW_SENSITIVE_PATIENT_DATA, Permission::VIEW_TREATMENT_PLANS,
        Permission::VIEW_LABORATORY_CASES, Permission::CREATE_LABORATORY_CASES, Permission::UPDATE_LABORATORY_CASES];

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
        DB::table('locales')->insertOrIgnore(['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true]);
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

    /**
     * @param  array<string, mixed>  $change
     * @return array<string, mixed>
     */
    private function input(array $change = []): array
    {
        return $change + ['patient_id' => $this->f['patient'], 'case_no' => 'LC-1', 'dentist_id' => $this->f['dentist'],
            'laboratory_id' => $this->lab, 'work_type' => 'Zirconia crown'];
    }

    /** @param array<string, mixed> $change */
    private function order(array $change = []): LaboratoryCase
    {
        $this->post($this->url(), $this->input($change))->assertRedirect()->assertSessionHasNoErrors();

        return LaboratoryCase::orderByDesc('id')->firstOrFail();
    }

    /** @return TestResponse<Response> */
    private function act(LaboratoryCase $case, string $action): TestResponse
    {
        return $this->patch($this->url()."/{$case->id}/{$action}");
    }

    private function planItem(string $status = 'accepted', ?int $patient = null): int
    {
        $this->seed(DiagnosisCodeSeeder::class);
        DB::table('currencies')->insertOrIgnore(['code' => 'AFN', 'english_name' => 'Afghani', 'minor_units' => 2, 'is_active' => true]);
        $who = ['clinic_id' => $this->f['clinic'], 'branch_id' => $this->f['branch'], 'patient_id' => $patient ?? $this->f['patient']];
        $number = DB::table('treatment_plans')->count() + 1;
        $plan = TreatmentPlan::factory()->state($who + ['primary_dentist_id' => $this->f['dentist'], 'plan_no' => 'TP-'.$number, 'created_by' => $this->f['user']])->create();
        $diagnosis = Diagnosis::factory()->state($who + ['dentist_id' => $this->f['dentist'], 'diagnosis_code' => DB::table('diagnosis_codes')->value('code'),
            'tooth_id' => DB::table('teeth')->orderBy('id')->offset($number)->value('id'), 'created_by' => $this->f['user']])->create();
        $factory = TreatmentPlanItem::factory()->state($who + ['plan_id' => $plan->id, 'diagnosis_id' => $diagnosis->id,
            'clinic_service_id' => $this->f['service'], 'created_by' => $this->f['user']]);

        return ($status === 'proposed' ? $factory : $factory->moved([$status], $this->f['user']))->create()->id;
    }

    public function test_a_case_is_ordered_edited_and_followed_to_fitting_with_an_audit_that_names_fields_only(): void
    {
        $case = $this->order(['case_no' => ' lc-1 ', 'material_specification' => "Secret zirconia\nsecond line",
            'authored_locale_code' => 'fa-AF', 'shade_code' => 'A2', 'notes' => 'Private lab note', 'plan_item_id' => $this->planItem()]);
        $this->assertSame(['LC-1', 'ordered', 'fa-AF'], [$case->case_no, $case->status->value, $case->authored_locale_code]);

        $this->put($this->url()."/{$case->id}", ['work_type' => 'Bridge', 'expected_back_at' => now()->addWeek()->format('Y-m-d\TH:i')])->assertSessionHasNoErrors();
        foreach (['send' => 'sent', 'receive' => 'received', 'fit' => 'fitted'] as $action => $status) {
            $this->act($case, $action)->assertSessionHasNoErrors();
            $this->assertSame($status, $case->refresh()->status->value);
        }
        $this->assertNotNull($case->sent_at);
        $this->assertNotNull($case->received_at);

        $logs = AuditLog::where('entity_type', 'laboratory_case')->orderBy('id')->get();
        $this->assertSame(['created', 'updated', 'sent', 'received', 'fitted'],
            $logs->map(fn (AuditLog $log) => str_replace('clinic.laboratory_case_', '', $log->action))->all());
        foreach ($logs as $log) {
            $this->assertSame([$this->actor->id, 51], [(int) $log->actor_id, $log->clinic_id]);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $recorded = DB::table('audit_log_changes')->get()->toJson();
        foreach (['Secret', 'Private', 'Bridge'] as $typed) {
            $this->assertStringNotContainsString($typed, $recorded);
        }

        $this->get($this->url())->assertInertia(fn (Assert $page) => $page->component('clinic/laboratory-cases/index')
            ->where('cases.data.0.case_no', 'LC-1')->where('cases.data.0.notes', 'Private lab note')->where('abilities.notes', true)
            ->where('laboratoryCasesUrl', $this->url()));
        $this->get($this->url().'?q=patient1&status=fitted&sort=case_no')->assertInertia(fn (Assert $page) => $page->where('cases.total', 1));
        $this->get($this->url().'?status=sent')->assertInertia(fn (Assert $page) => $page->where('cases.total', 0));
    }

    public function test_the_case_number_is_unique_in_the_clinic_and_bad_input_is_refused(): void
    {
        $this->order();
        $this->post($this->url(), $this->input(['case_no' => 'lc-1']))->assertSessionHasErrors('case_no');
        foreach (['case_no' => 'a b', 'work_type' => str_repeat('x', 41), 'notes' => "bad\u{202E}", 'expected_back_at' => 'soon',
            'authored_locale_code' => 'zz', 'status' => 'sent'] as $field => $value) {
            $this->post($this->url(), $this->input(['case_no' => 'LC-2', $field => $value]))->assertSessionHasErrors($field);
        }
        $this->assertDatabaseCount('laboratory_cases', 1);

        // Another clinic may use the same number.
        $other = $this->fixture(52);
        $lab = DentalLaboratory::factory()->create(['clinic_id' => 52])->id;
        $this->actingAs($this->staff($other));
        $this->post($this->url($other), $this->input(['patient_id' => $other['patient'], 'dentist_id' => $other['dentist'], 'laboratory_id' => $lab]))
            ->assertSessionHasNoErrors();
    }

    public function test_records_of_another_clinic_or_patient_cannot_be_linked(): void
    {
        $other = $this->fixture(52);
        $lab = DentalLaboratory::factory()->create(['clinic_id' => 52])->id;
        foreach (['patient_id' => $other['patient'], 'dentist_id' => $other['dentist'], 'laboratory_id' => $lab] as $field => $value) {
            $this->post($this->url(), $this->input([$field => $value]))->assertSessionHasErrors($field);
        }
        foreach ([$this->planItem('proposed'), $this->planItem('accepted', $this->f['patient2'])] as $item) {
            $this->post($this->url(), $this->input(['plan_item_id' => $item]))->assertSessionHasErrors('plan_item_id');
        }
        DB::table('dental_laboratories')->where('id', $this->lab)->update(['status' => 'inactive']);
        $this->post($this->url(), $this->input())->assertSessionHasErrors('laboratory_id');
        $this->assertDatabaseCount('laboratory_cases', 0);

        // The database refuses the cross-clinic link too.
        $this->expectException(QueryException::class);
        LaboratoryCase::factory()->create(['clinic_id' => 51, 'branch_id' => $this->f['branch'], 'patient_id' => $this->f['patient'],
            'dentist_id' => $this->f['dentist'], 'laboratory_id' => $lab]);
    }

    public function test_states_only_move_forward_and_sent_instructions_are_frozen(): void
    {
        $case = $this->order();
        foreach (['receive', 'fit'] as $action) {
            $this->act($case, $action)->assertSessionHasErrors('status');
        }
        $this->post($this->url()."/{$case->id}/remake", ['case_no' => 'LC-2'])->assertSessionHasErrors('status');

        // An expected date already past cannot be sent.
        $url = $this->url()."/{$case->id}";
        $this->put($url, ['expected_back_at' => now()->subDay()->format('Y-m-d\TH:i')])->assertSessionHasNoErrors();
        $this->act($case, 'send')->assertSessionHasErrors('status');
        $this->put($url, ['expected_back_at' => null])->assertSessionHasNoErrors();
        $this->act($case, 'send')->assertSessionHasNoErrors();

        $this->put($url, ['work_type' => 'Other'])->assertSessionHasErrors('status');
        $this->put($url, ['work_type' => 'Zirconia crown', 'notes' => 'Call the lab'])->assertSessionHasNoErrors();
        $this->act($case, 'send')->assertSessionHasErrors('status');
        $this->act($case, 'cancel')->assertSessionHasNoErrors();
        foreach (['send', 'receive', 'cancel'] as $action) {
            $this->act($case, $action)->assertSessionHasErrors('status');
        }
        $this->put($url, ['notes' => 'Late'])->assertSessionHasErrors('status');

        foreach ([['work_type' => 'Changed'], ['status' => 'ordered']] as $change) {
            try {
                DB::table('laboratory_cases')->where('id', $case->id)->update($change);
                $this->fail('A cancelled case changed.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(QueryException::class);
        DB::table('laboratory_cases')->where('id', $case->id)->delete();
    }

    public function test_a_remake_closes_the_original_and_orders_a_linked_copy(): void
    {
        $case = $this->order(['notes' => 'Original only', 'material_specification' => 'PFM', 'authored_locale_code' => 'fa-AF']);
        $this->act($case, 'send');
        $this->act($case, 'receive');
        $this->post($this->url()."/{$case->id}/remake", ['case_no' => 'lc-1'])->assertSessionHasErrors('case_no');
        $this->assertSame('received', $case->refresh()->status->value);

        $this->post($this->url()."/{$case->id}/remake", ['case_no' => 'lc-1-r'])->assertSessionHasNoErrors();
        $copy = LaboratoryCase::where('case_no', 'LC-1-R')->sole();
        $this->assertSame(['remake', 'ordered', $case->id, 'PFM', null],
            [$case->refresh()->status->value, $copy->status->value, $copy->remake_of_case_id, $copy->material_specification, $copy->notes]);
        $this->post($this->url()."/{$case->id}/remake", ['case_no' => 'LC-3'])->assertSessionHasErrors('status');
        $this->get($this->url())->assertInertia(fn (Assert $page) => $page->where('cases.data.0.remake_of', 'LC-1'));
    }

    public function test_another_clinic_and_a_user_without_the_branch_or_permission_are_refused(): void
    {
        $case = $this->order();
        $other = $this->fixture(52);
        $outsider = $this->staff($other);
        $this->actingAs($outsider)->get($this->url())->assertForbidden();
        $this->patch($this->url()."/{$case->id}/send")->assertForbidden();
        // Their own branch address does not reach the other clinic's case.
        $this->patch($this->url($other)."/{$case->id}/send")->assertNotFound();
        $this->get($this->url($other))->assertInertia(fn (Assert $page) => $page->where('cases.total', 0));

        $second = ['branch' => DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'TWO', 'name' => 'Two', 'status' => 'draft'])] + $this->f;
        $this->actingAs($this->staff($second))->get($this->url())->assertForbidden();
        $this->patch($this->url($second)."/{$case->id}/send")->assertNotFound();

        foreach ([Permission::VIEW_PATIENTS, Permission::VIEW_LABORATORY_CASES] as $missing) {
            $this->actingAs($this->staff($this->f, array_values(array_diff(self::ALL, [$missing]))))->get($this->url())->assertForbidden();
        }
        $this->actingAs($this->staff($this->f, [Permission::VIEW_PATIENTS, Permission::VIEW_LABORATORY_CASES]));
        $this->post($this->url(), $this->input(['case_no' => 'LC-2']))->assertForbidden();
        $this->patch($this->url()."/{$case->id}/send")->assertForbidden();
        $this->get($this->url().'/options')->assertForbidden();
        $this->assertSame('ordered', $case->refresh()->status->value);
    }

    public function test_notes_and_plan_items_need_their_own_permissions(): void
    {
        $case = $this->order(['notes' => 'Private lab note']);
        $item = $this->planItem();
        $this->actingAs($this->staff($this->f, [Permission::VIEW_PATIENTS, Permission::VIEW_LABORATORY_CASES,
            Permission::CREATE_LABORATORY_CASES, Permission::UPDATE_LABORATORY_CASES]));
        $this->get($this->url())->assertInertia(fn (Assert $page) => $page->where('abilities.notes', false)->missing('cases.data.0.notes'));
        $this->post($this->url(), $this->input(['case_no' => 'LC-2', 'notes' => 'x']))->assertForbidden();
        $this->post($this->url(), $this->input(['case_no' => 'LC-2', 'plan_item_id' => $item]))->assertForbidden();
        $this->put($this->url()."/{$case->id}", ['notes' => null, 'work_type' => 'Bridge'])->assertSessionHasNoErrors();
        $this->assertSame(['Private lab note', 'Bridge'], [$case->refresh()->notes, $case->work_type]);
    }

    public function test_a_closed_patient_takes_no_new_work_but_work_can_still_arrive(): void
    {
        $case = $this->order();
        $this->act($case, 'send')->assertSessionHasNoErrors();
        DB::table('patients')->where('id', $this->f['patient'])->update(['status' => 'deceased']);
        $this->post($this->url(), $this->input(['case_no' => 'LC-2']))->assertSessionHasErrors('patient_id');
        $this->put($this->url()."/{$case->id}", ['notes' => 'x'])->assertSessionHasErrors('patient_id');
        $this->act($case, 'receive')->assertSessionHasNoErrors();
        $this->act($case, 'fit')->assertSessionHasErrors('patient_id');
        $this->act($case, 'cancel')->assertSessionHasNoErrors();
    }

    public function test_the_options_list_patients_of_the_branch_and_their_linkable_items(): void
    {
        $item = $this->planItem();
        $this->planItem('proposed');
        $this->getJson($this->url().'/options?q=Patient1&patient_id='.$this->f['patient'])->assertOk()
            ->assertJsonCount(1, 'patients')->assertJsonPath('plan_items.0.id', $item)->assertJsonCount(1, 'plan_items');
    }

    public function test_the_demo_seeder_is_idempotent(): void
    {
        DentalLaboratory::factory()->create(['clinic_id' => 51, 'code' => 'DEMO-LAB']);
        $this->seed(LaboratoryCaseSeeder::class);
        $this->seed(LaboratoryCaseSeeder::class);
        $this->assertSame(['DEMO-CASE'], LaboratoryCase::pluck('case_no')->all());
        $this->assertSame(1, AuditLog::where('action', 'clinic.laboratory_case_seeded')->count());
    }
}
