<?php

namespace Tests\Feature;

use App\Http\Requests\Patients\RevokePatientBranchAccessRequest;
use App\Http\Requests\Patients\StorePatientBranchAccessRequest;
use App\Http\Requests\Patients\UpdatePatientBranchAccessRequest;
use App\Models\Clinics\Clinic;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientBranchAccess;
use App\Models\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PatientBranchAccessValidationTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertEmpty(DB::connection()->getConfig('url'));
        $this->assertSame('', DB::selectOne('PRAGMA database_list')->file);
        $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Route::model('clinic', Clinic::class);
        Route::model('branch', ClinicBranch::class);
        Route::prefix('test/table-050/{clinic}/{branch}')->middleware(SubstituteBindings::class)->group(function (): void {
            Route::post('/', fn (StorePatientBranchAccessRequest $request) => response()->json($request->validated()));
            Route::put('/{grant}', fn (UpdatePatientBranchAccessRequest $request) => response()->noContent());
            Route::post('/{grant}/revoke', fn (RevokePatientBranchAccessRequest $request) => response()->noContent());
        });
    }

    public function test_valid_creation_uses_trusted_context_and_normalizes_utc_expiry(): void
    {
        [$patient, $branch, $actor] = $this->context();
        $now = now('UTC')->startOfSecond()->toImmutable();
        $this->travelTo($now);
        $expiry = $now->addDays(30);
        $input = [...$this->input($patient, $branch), 'expires_at' => $expiry->setTimezone('Asia/Kabul')->format('Y-m-d\TH:i:sP')];
        $this->actingAs($actor)->postJson($this->url($branch), $input)
            ->assertOk()->assertExactJson([...$input, 'expires_at' => $expiry->toDateTimeString()]);
        $this->postJson($this->url($branch), [
            ...$input, 'grant_basis' => 'registration', 'purpose' => 'registration', 'expires_at' => null,
        ])->assertOk();
        $this->assertDatabaseCount('patient_branch_access', 0);
    }

    public function test_scope_missing_fields_and_protected_inputs_are_rejected(): void
    {
        [$patient, $branch, $actor] = $this->context();
        [$foreignPatient, $foreignBranch] = $this->context(51);
        $input = $this->input($patient, $branch);
        $url = $this->url($branch);
        $this->postJson($url, $input)->assertForbidden();
        $this->actingAs($actor)->postJson($this->url($foreignBranch), $input)->assertForbidden();
        $this->postJson($url, [])->assertUnprocessable()
            ->assertJsonValidationErrors(['patient_id', 'branch_id', 'grant_basis', 'purpose']);
        $missing = $this->postJson($url, [...$input, 'patient_id' => 99999, 'branch_id' => 99999])
            ->assertUnprocessable()->assertJsonValidationErrors(['patient_id', 'branch_id'])->json('errors');
        $this->postJson($url, [...$input, 'patient_id' => $foreignPatient->id, 'branch_id' => $foreignBranch->id])
            ->assertUnprocessable()->assertJsonPath('errors', $missing);
        $protected = [
            'id' => 99, 'clinic_id' => 51, 'grant_status' => 'active', 'granted_by' => null,
            'granted_at' => now()->toDateTimeString(), 'revoked_by' => 9, 'revoked_at' => null,
        ];
        $this->postJson($url, $input + $protected + ['patient_note' => 'synthetic'])->assertUnprocessable()
            ->assertJsonValidationErrors([...array_keys($protected), 'request']);
    }

    public function test_invalid_codes_and_expiry_boundaries_are_rejected(): void
    {
        [$patient, $branch, $actor] = $this->context();
        $now = now('UTC')->startOfSecond()->toImmutable();
        $this->travelTo($now);
        $input = $this->input($patient, $branch);
        $this->actingAs($actor);
        foreach ([
            ['grant_basis', 'transfer'], ['purpose', 'other'], ['purpose', 'referral'],
            ['grant_basis', str_repeat('x', 41)], ['purpose', str_repeat('x', 41)],
            ['expires_at', 'invalid'], ['expires_at', '2099-02-30T12:00:00Z'],
            ['expires_at', '2099-01-01T12:00:00'], ['expires_at', $now->toDateTimeString()],
            ['expires_at', $now->format('Y-m-d\TH:i:sP')], ['expires_at', null],
            ['expires_at', $now->addDays(30)->addSecond()->format('Y-m-d\TH:i:sP')],
        ] as [$field, $value]) {
            $this->postJson($this->url($branch), [...$input, $field => $value])->assertUnprocessable()
                ->assertJsonValidationErrors($field);
        }
    }

    public function test_duplicate_and_terminal_lifecycle_requests_are_controlled_without_writes(): void
    {
        [$patient, $branch, $actor] = $this->context();
        [$otherPatient, $otherBranch, $otherActor] = $this->context(51);
        $grant = PatientBranchAccess::factory()->forContext($patient, $branch, $actor)->create();
        $foreign = PatientBranchAccess::factory()->forContext($otherPatient, $otherBranch, $otherActor)->create();
        $base = $this->url($branch);
        $path = $base.'/'.$grant->id;
        $input = $this->input($patient, $branch);

        $this->actingAs($actor)->postJson($base, $input)->assertUnprocessable()->assertJsonValidationErrors('branch_id');
        $this->putJson($path, [])->assertUnprocessable()->assertJsonValidationErrors('request');
        $this->putJson($path, ['patient_id' => null, 'expires_at' => null, 'grant_status' => 'expired'])
            ->assertUnprocessable()->assertJsonValidationErrors(['patient_id', 'expires_at', 'grant_status']);
        $missing = $this->postJson($base.'/99999/revoke', [])->assertUnprocessable()->assertJsonValidationErrors('grant')->json('errors');
        $this->postJson($base.'/'.$foreign->id.'/revoke', [])->assertUnprocessable()->assertJsonPath('errors', $missing);
        $this->postJson($path.'/revoke', ['revoked_by' => $actor->id, 'revoked_at' => null, 'grant_status' => 'revoked'])
            ->assertUnprocessable()->assertJsonValidationErrors(['revoked_by', 'revoked_at', 'grant_status']);
        $this->postJson($path.'/revoke', [])->assertNoContent();
        $this->assertSame('active', $grant->refresh()->grant_status);
        $grant->forceFill(['grant_status' => 'revoked', 'revoked_by' => $actor->id, 'revoked_at' => now('UTC')])->saveOrFail();
        $this->postJson($path.'/revoke', [])->assertUnprocessable()->assertJsonValidationErrors('grant');
        $this->putJson($path, ['grant_status' => 'active'])->assertUnprocessable()->assertJsonValidationErrors('grant_status');
        $this->postJson($base, $input)->assertOk();
        $this->assertDatabaseCount('patient_branch_access', 2);
    }

    public function test_elapsed_grants_do_not_block_new_requests_and_expired_history_cannot_be_revoked(): void
    {
        [$patient, $branch, $actor] = $this->context();
        $grantId = DB::table('patient_branch_access')->insertGetId([
            'clinic_id' => $branch->clinic_id, 'patient_id' => $patient->id, 'branch_id' => $branch->id,
            'grant_basis' => 'registration', 'purpose' => 'registration', 'grant_status' => 'active',
            'granted_by' => $actor->id, 'granted_at' => '2020-01-01 00:00:00', 'expires_at' => '2020-01-02 00:00:00',
        ]);
        $base = $this->url($branch);
        $this->actingAs($actor)->postJson($base, $this->input($patient, $branch))->assertOk();
        $this->assertDatabaseHas('patient_branch_access', ['id' => $grantId, 'grant_status' => 'active']);
        DB::table('patient_branch_access')->where('id', $grantId)->update(['grant_status' => 'expired']);
        $this->postJson($base.'/'.$grantId.'/revoke', [])->assertUnprocessable()->assertJsonValidationErrors('grant');
        $this->assertDatabaseCount('patient_branch_access', 1);
    }

    public function test_messages_use_the_english_dari_and_pashto_catalogs(): void
    {
        [$patient, $branch, $actor] = $this->context();
        $input = [...$this->input($patient, $branch), 'purpose' => 'referral'];
        $english = 'This purpose is not allowed for the selected grant basis.';
        foreach (['en', 'fa-AF', 'ps-AF'] as $locale) {
            app()->setLocale($locale);
            $expected = $locale === 'en' ? $english : json_decode(file_get_contents(lang_path($locale.'.json')), true)[$english];
            if ($locale !== 'en') {
                $this->assertNotSame($english, $expected);
            }
            $this->actingAs($actor)->postJson($this->url($branch), $input)->assertUnprocessable()
                ->assertJsonPath('errors.purpose.0', $expected);
        }
    }

    /** @return array{Patient, ClinicBranch, User} */
    private function context(int $clinic = 50): array
    {
        $this->ensureClinic($clinic);
        $branchId = DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => 'PBA', 'name' => 'Fixture']);
        $branch = ClinicBranch::query()->findOrFail($branchId);
        $actor = User::factory()->create(['scope' => 'clinic']);
        DB::table('user_branch_memberships')->insert([
            'clinic_id' => $clinic, 'branch_id' => $branchId, 'user_id' => $actor->id,
            'starts_at' => now('UTC')->subDay()->toDateTimeString(), 'status' => 'active',
        ]);

        return [Patient::factory()->registeredAt($branch, $actor, 'PT-000001')->create(), $branch, $actor];
    }

    private function input(Patient $patient, ClinicBranch $branch): array
    {
        return [
            'patient_id' => $patient->id, 'branch_id' => $branch->id,
            'grant_basis' => 'manual_approval', 'purpose' => 'care', 'expires_at' => now('UTC')->addDay()->format('Y-m-d\TH:i:sP'),
        ];
    }

    private function url(ClinicBranch $branch): string
    {
        return "/test/table-050/{$branch->clinic_id}/{$branch->id}";
    }
}
