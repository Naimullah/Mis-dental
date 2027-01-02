<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Permissions\Permission;
use App\Models\Prescriptions\Prescription;
use App\Models\Prescriptions\PrescriptionItem;
use App\Models\Prescriptions\PrescriptionSafetyReview as Review;
use App\Services\Audit\AuditTrail;
use App\Services\RolePermissions\RolePermissionMatrixSync;
use Database\Seeders\Prescriptions\DemoPrescriptionSafetyReviewSeeder;
use Database\Seeders\Prescriptions\DemoPrescriptionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

final class PrescriptionSafetyReviewTest extends TestCase
{
    use BuildsPrescriptionFixtures;

    private const ALL = [
        Permission::VIEW_PATIENTS, Permission::VIEW_SENSITIVE_PATIENT_DATA, Permission::VIEW_PRESCRIPTIONS,
        Permission::CREATE_PRESCRIPTIONS, Permission::UPDATE_PRESCRIPTIONS, Permission::CANCEL_PRESCRIPTIONS,
        Permission::SIGN_PRESCRIPTIONS, Permission::PRINT_PRESCRIPTIONS, Permission::VIEW_PATIENT_ALLERGIES,
        Permission::VIEW_PATIENT_MEDICATIONS, Permission::VIEW_PRESCRIPTION_ITEMS,
        Permission::CREATE_PRESCRIPTION_ITEMS, Permission::UPDATE_PRESCRIPTION_ITEMS,
        Permission::VIEW_PRESCRIPTION_SAFETY_REVIEWS, Permission::CREATE_PRESCRIPTION_SAFETY_REVIEWS,
        Permission::UPDATE_PRESCRIPTION_SAFETY_REVIEWS, Permission::OVERRIDE_PRESCRIPTION_SAFETY_REVIEWS,
    ];

    private const WARNING = ['warning_type' => 'medication', 'finding_text' => 'Private finding'];
    private const DECISION = ['decision_reason' => 'Private decision'];
    private const COMPLETE = ['finding_text' => 'Private summary', 'confirmed' => true];
    private const TABLE = 'prescription_safety_reviews';

    private function draft(bool $items = true): array
    {
        [$f, $actor, $base, $draft] = $this->setupBranch();
        $id = $this->postJson($base, $draft)->assertCreated()->json('id');
        if ($items) {
            PrescriptionItem::factory()->forPrescription(Prescription::sole())->create();
        }

        return [$f, $actor, "$base/$id", "$base/$id/safety-reviews"];
    }

    private function allergy(array $f): int
    {
        return DB::table('patient_allergies')->insertGetId(['clinic_id' => $f['clinic'], 'patient_id' => $f['patient'],
            'created_at' => now(), 'updated_at' => now(), 'substance_name' => 'Fixture', 'reaction' => 'Synthetic', 'severity' => 'mild']);
    }

    public function test_schema_origin_and_permanent_retention(): void
    {
        [$f, $actor, , $url] = $this->draft();
        $this->assertSame(['id', 'clinic_id', 'prescription_id', 'patient_allergy_id', 'warning_type', 'finding_text',
            'review_status', 'reviewed_by', 'reviewed_at', 'decision_reason', 'context_fingerprint'], Schema::getColumnListing(self::TABLE));
        $this->assertTrue(Schema::hasIndex(self::TABLE, ['clinic_id', 'prescription_id', 'patient_allergy_id', 'reviewed_by']));
        $review = Review::factory()->forPrescription(Prescription::sole())->create();
        $this->assertTrue($review->prescription->is(Prescription::sole()));
        $table = DB::table(self::TABLE);
        $values = (array) $table->first();
        unset($values['id']);
        foreach ([['clinic_id' => 52], ['prescription_id' => 98765], ['warning_type' => 'allergy'], ['warning_type' => 'overall'],
            ['review_status' => 'approved'], ['reviewed_by' => $actor->id], ['reviewed_at' => now()], ['decision_reason' => 'bad'],
            ['finding_text' => ' '], ['context_fingerprint' => str_repeat('g', 64)], ['patient_allergy_id' => $this->allergy($f)]] as $bad) {
            $this->rejected(fn () => $table->insert($bad + $values));
        }
        $decision = ['review_status' => 'resolved', 'reviewed_by' => $actor->id, 'reviewed_at' => now()->utc(), 'decision_reason' => 'fixture'];
        $this->rejected(fn () => $table->insert($decision + $values));
        foreach ([['id' => 2], ['decision_reason' => ' '], ['reviewed_at' => 'bad'], ['reviewed_by' => $f['user']],
            ['warning_type' => 'medication'], ['finding_text' => 'altered']] as $bad) {
            $this->rejected(fn () => $table->update($bad + $decision));
        }
        $this->rejected(fn () => DB::statement('INSERT OR REPLACE INTO prescription_safety_reviews SELECT * FROM prescription_safety_reviews'));
        $this->rejected(fn () => $table->delete());
        $this->deleteJson($url)->assertStatus(405);
        $this->expectException(RuntimeException::class);
        (require database_path('migrations/prescriptions/2026_12_31_232000_create_prescription_safety_reviews_table.php'))->down();
    }

    public function test_warning_decision_completion_signature_and_retained_cancelled_history(): void
    {
        [$f, $actor, $rx, $url] = $this->draft();
        $allergy = $this->allergy($f);
        $this->getJson($url)->assertJsonCount(0, 'reviews')->assertJsonPath('allergies.0.id', $allergy)
            ->assertJsonPath('items.0.quantity', '1.0000')->assertHeader('Cache-Control', 'no-store, private');
        $version = $this->version($url);
        $id = $this->postJson($url, $version + ['warning_type' => 'allergy', 'patient_allergy_id' => $allergy] + self::WARNING)
            ->assertCreated()->assertExactJson(['id' => 1])->json('id');
        $this->postJson("$url/complete", $this->version($url) + self::COMPLETE)->assertJsonValidationErrors('review');
        $this->patchJson("$url/$id/resolve", $version + self::DECISION)->assertJsonValidationErrors('version');
        $this->patchJson("$url/$id/resolve", $this->version($url) + self::DECISION)->assertOk();
        $this->patchJson("$url/$id/override", $this->version($url) + self::DECISION)->assertJsonValidationErrors('review');
        $this->getJson($url)->assertJsonPath('reviews.0.reviewed_by', $actor->id)->assertJsonPath('reviews.0.review_status', 'resolved')
            ->assertJsonPath('reviews.0.decision_reason', 'Private decision')->assertJsonPath('reviews.0.finding_text', 'Private finding')
            ->assertJsonMissingPath('reviews.0.context_fingerprint');
        $this->getJson($rx)->assertJsonPath('readyToSign', false)->assertDontSee('Private decision');
        $this->postJson("$url/complete", $this->version($url) + self::COMPLETE)->assertCreated();
        $this->getJson($rx)->assertJsonPath('readyToSign', true);
        $this->patchJson("$rx/sign", $this->version($rx))->assertOk();
        $this->postJson("$rx/print", $this->version($rx))->assertOk()->assertDontSee('Private finding')->assertDontSee('Private summary');
        foreach (['signed', 'cancelled'] as $status) {
            if ($status === 'cancelled') {
                $this->patchJson("$rx/cancel-signed", $this->version($rx) + ['reason' => 'replaced'])->assertOk();
                $this->postJson("$rx/print", $this->version($rx))->assertUnprocessable();
            }
            $v = $this->version($url);
            $this->getJson($url)->assertJsonCount(2, 'reviews')->assertJsonPath('status', $status)->assertJsonPath('can.create', false);
            $this->postJson($url, $v + self::WARNING)->assertJsonValidationErrors('status');
            $this->postJson("$url/complete", $v + self::COMPLETE)->assertJsonValidationErrors('status');
            $this->patchJson("$url/$id/resolve", $v + self::DECISION)->assertJsonValidationErrors('status');
            $this->rejected(fn () => DB::table(self::TABLE)->update(['finding_text' => 'altered']));
            $this->rejected(fn () => Review::factory()->forPrescription(Prescription::sole())->create());
        }
        $logs = AuditLog::where('entity_type', 'prescription_safety_review')->orderBy('id')->get();
        $this->assertSame(['prescription_safety_review.created', 'prescription_safety_review.resolved',
            'prescription_safety_review.completed'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $this->assertSame(0, DB::table('audit_log_changes')->whereIn('audit_log_id', $logs->modelKeys())->count());
        foreach (['Private finding', 'Private decision', 'Private summary', 'patient_allergy_id', 'context_fingerprint'] as $private) {
            $this->assertStringNotContainsString($private, Review::all()->toJson().$logs->toJson());
        }
        $this->assertStringNotContainsString('Private', DB::table(self::TABLE)->get()->toJson());
    }

    public function test_no_warning_requires_explicit_review_and_new_warning_invalidates_even_after_override(): void
    {
        [, , $rx, $url] = $this->draft();
        $token = $this->version($rx);
        $v = $this->version($url);
        $this->patchJson("$rx/sign", $token)->assertJsonValidationErrors('prescription');
        $this->postJson("$url/complete", $v + ['confirmed' => false] + self::COMPLETE)->assertJsonValidationErrors('confirmed');
        $this->postJson("$url/complete", $v + self::COMPLETE)->assertCreated();
        $this->getJson($rx)->assertJsonPath('readyToSign', true);
        $id = $this->postJson($url, $this->version($url) + self::WARNING)->assertCreated()->json('id');
        $this->patchJson("$rx/sign", $token)->assertJsonValidationErrors('prescription');
        $this->patchJson("$url/$id/override", $this->version($url) + self::DECISION)->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'prescription_safety_review.overridden', 'actor_id' => auth()->id()]);
        $this->patchJson("$rx/sign", $token)->assertJsonValidationErrors('prescription');
        $this->postJson("$url/complete", $this->version($url) + self::COMPLETE)->assertCreated();
        $this->patchJson("$rx/sign", $token)->assertOk();
    }

    public function test_changed_history_items_and_draft_require_current_evidence(): void
    {
        [$f, $actor, $rx, $url] = $this->draft(false);
        $this->postJson("$url/complete", $this->version($url) + self::COMPLETE)->assertUnprocessable();
        $item = PrescriptionItem::factory()->forPrescription(Prescription::sole())->create();
        $this->postJson($url, $this->version($url) + self::WARNING)->assertCreated();
        $stale = $this->version($url);
        $this->allergy($f);
        $this->patchJson("$url/1/resolve", $stale + self::DECISION)->assertJsonValidationErrors('version');
        $this->postJson("$url/complete", $this->version($url) + self::COMPLETE)->assertJsonValidationErrors('review');
        $this->patchJson("$url/1/resolve", $this->version($url) + self::DECISION)->assertOk();
        foreach ([
            fn () => $this->allergy($f),
            fn () => DB::table('patient_medications')->insert(['clinic_id' => 51, 'patient_id' => $f['patient'], 'created_at' => now(),
                'updated_at' => now(), 'medication_name' => 'Fixture', 'dose_text' => 'Fixture', 'frequency_text' => 'Fixture',
                'started_on' => '2026-01-01', 'recorded_by' => $actor->id]),
            fn () => $this->putJson("$rx/items/1", $this->version($rx) + ['dose' => '2 demo units'] + $item->only(PrescriptionItem::FIELDS))->assertOk(),
            fn () => $this->putJson($rx, $this->version($rx) + ['dentist_id' => $f['dentist'], 'prescribed_at' => '2026-01-04 11:00:00'])->assertOk(),
        ] as $change) {
            $this->postJson("$url/complete", $this->version($url) + self::COMPLETE)->assertCreated();
            $v = $this->version($url);
            $change();
            $this->getJson($rx)->assertJsonPath('readyToSign', false);
            $this->postJson("$url/complete", $v + self::COMPLETE)->assertJsonValidationErrors('version');
            $this->patchJson("$rx/sign", $this->version($rx))->assertJsonValidationErrors('prescription');
        }
        $this->getJson($url)->assertJsonPath('medications.0.medication_name', 'Fixture');
    }

    public function test_scope_checks_for_allergies_prescriptions_and_branch_membership(): void
    {
        [$f, $actor, $rx, $url] = $this->draft();
        $other = $this->fixture(52, true);
        $foreign = $this->staff($other, true);
        $otherBranch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'SECOND', 'name' => 'Second', 'status' => 'draft']);
        $neighbour = $this->staff(['branch' => $otherBranch] + $f);
        $v = $this->version($url);
        foreach ([$this->allergy($other), $this->allergy(['patient' => $f['patient2']] + $f)] as $allergy) {
            $bad = ['warning_type' => 'allergy', 'patient_allergy_id' => $allergy];
            $this->postJson($url, $bad + $v + self::WARNING)->assertJsonValidationErrors('patient_allergy_id');
            $this->rejected(fn () => Review::factory()->forPrescription(Prescription::sole())->create($bad));
        }
        $this->getJson($url)->assertJsonCount(0, 'allergies');
        $id = $this->postJson($url, $v + self::WARNING)->assertCreated()->json('id');
        $v = $this->version($url);
        foreach ([$foreign, $neighbour, $this->staff($f, false, [])] as $outsider) {
            $this->actingAs($outsider)->getJson($url)->assertForbidden()->assertDontSee('Private finding');
            $this->postJson($url, $v + self::WARNING)->assertForbidden();
            $this->patchJson("$url/$id/resolve", $v + self::DECISION)->assertForbidden();
        }
        $foreignUrl = "/clinics/52/branches/{$other['branch']}/prescriptions/".basename($rx).'/safety-reviews';
        $this->actingAs($foreign)->getJson($foreignUrl)->assertNotFound();
        $this->patchJson("$foreignUrl/$id/resolve", $v + self::DECISION)->assertNotFound();
        $this->actingAs($neighbour)->getJson("/clinics/51/branches/$otherBranch/prescriptions/".basename($rx).'/safety-reviews')->assertNotFound();
        $another = Prescription::factory()->forPatient(51, $f['branch'], $f['patient2'], $f['dentist'])->create();
        $anotherUrl = dirname($rx)."/{$another->id}/safety-reviews";
        $this->actingAs($actor)->getJson($anotherUrl)->assertJsonCount(0, 'reviews');
        $this->patchJson("$anotherUrl/$id/resolve", $this->version($anotherUrl) + self::DECISION)->assertNotFound();
        $this->assertDatabaseHas(self::TABLE, ['id' => $id, 'review_status' => 'pending']);
    }

    public function test_explicit_grants_assigned_prescriber_and_signer_identity(): void
    {
        [$f, $actor, $rx, $url] = $this->draft();
        $v = $this->version($url);
        foreach ([Permission::VIEW_PRESCRIPTION_ITEMS, Permission::VIEW_PRESCRIPTION_SAFETY_REVIEWS, Permission::VIEW_PATIENT_ALLERGIES,
            Permission::VIEW_PATIENT_MEDICATIONS, Permission::VIEW_SENSITIVE_PATIENT_DATA] as $missing) {
            $user = $this->staff($f, false, array_values(array_diff(self::ALL, [$missing])));
            $this->actingAs($user)->getJson($url)->assertForbidden();
            $this->postJson($url, $v + self::WARNING)->assertForbidden();
        }
        $this->actingAs($this->staff($f))->postJson($url, $v + self::WARNING)->assertCreated();
        $v = $this->version($url);
        $this->patchJson("$url/1/resolve", $v + self::DECISION)->assertForbidden();
        $this->postJson("$url/complete", $v + self::COMPLETE)->assertForbidden();
        $this->actingAs($actor)->patchJson("$url/1/resolve", $v + self::DECISION)->assertOk();
        $this->postJson("$url/complete", $this->version($url) + self::COMPLETE)->assertCreated();
        $next = $this->staff($f, true, array_values(array_diff(self::ALL, [Permission::OVERRIDE_PRESCRIPTION_SAFETY_REVIEWS])));
        $this->actingAs($next)->patchJson("$rx/sign", $this->version($rx))->assertJsonValidationErrors('prescription');
        $this->postJson($url, $this->version($url) + self::WARNING)->assertCreated();
        $this->patchJson("$url/3/override", $this->version($url) + self::DECISION)->assertForbidden();
        $this->patchJson("$url/3/resolve", $this->version($url) + self::DECISION)->assertOk();
        DB::table('roles')->insert(['code' => 'rx_reviews', 'name' => 'Fixture', 'scope' => 'clinic', 'is_system' => true]);
        config(['role-permission-matrix' => ['rx_reviews' => ['clinic.*']]]);
        $plan = app(RolePermissionMatrixSync::class)->sync(false, false);
        foreach (['view', 'create', 'update', 'override'] as $action) {
            $this->assertNotContains('rx_reviews:clinic.prescription_safety_reviews.'.$action, $plan['add']);
        }
    }

    public function test_rejects_spoofing_invalid_warnings_and_missing_reasons(): void
    {
        [$f, , , $url] = $this->draft();
        $this->getJson($url.'?q=test')->assertUnprocessable();
        $v = $this->version($url);
        foreach (['clinic_id', 'prescription_id', 'review_status', 'reviewed_by', 'reviewed_at', 'context_fingerprint', 'decision_reason'] as $field) {
            $this->postJson($url, $v + [$field => 1] + self::WARNING)->assertUnprocessable();
        }
        foreach ([['warning_type' => 'overall'], ['warning_type' => 'unknown'], ['warning_type' => 'allergy'],
            ['patient_allergy_id' => $this->allergy($f)], ['finding_text' => ' '], ['finding_text' => "bad\0text"]] as $bad) {
            $this->postJson($url, $bad + $this->version($url) + self::WARNING)->assertUnprocessable();
        }
        $this->postJson($url, $this->version($url) + self::WARNING)->assertCreated();
        foreach (['override', 'resolve'] as $action) {
            $this->patchJson("$url/1/$action", $this->version($url) + ['decision_reason' => '  '])->assertJsonValidationErrors('decision_reason');
        }
        $this->assertDatabaseHas(self::TABLE, ['review_status' => 'pending', 'reviewed_by' => null]);
    }

    public function test_failed_audit_rolls_back_and_unaudited_decisions_cannot_authorize_issuance(): void
    {
        [, $actor, $rx, $url] = $this->draft();
        $this->postJson($url, $this->version($url) + self::WARNING)->assertCreated();
        DB::statement("CREATE TRIGGER fail_review BEFORE INSERT ON audit_logs WHEN NEW.entity_type = 'prescription_safety_review' BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
        $this->postJson($url, $this->version($url) + self::WARNING)->assertStatus(500)->assertDontSee('Private finding');
        $this->patchJson("$url/1/override", $this->version($url) + self::DECISION)->assertStatus(500)->assertDontSee('Private decision');
        $this->assertDatabaseCount(self::TABLE, 1);
        $this->assertDatabaseHas(self::TABLE, ['review_status' => 'pending', 'reviewed_by' => null]);
        DB::statement('DROP TRIGGER fail_review');
        DB::table(self::TABLE)->update(['review_status' => 'resolved', 'reviewed_by' => $actor->id,
            'reviewed_at' => now()->utc(), 'decision_reason' => encrypt('synthetic', false)]);
        $this->postJson("$url/complete", $this->version($url) + self::COMPLETE)->assertCreated();
        $this->patchJson("$rx/sign", $this->version($rx))->assertJsonValidationErrors('prescription');
    }

    public function test_demo_seed_only_produces_a_single_pending_warning(): void
    {
        $this->setupBranch();
        DB::table('clinics')->where('id', 51)->update(['code' => 'DEMO-KABUL']);
        $this->seed(DemoPrescriptionSafetyReviewSeeder::class);
        $this->assertDatabaseCount(self::TABLE, 0);
        $this->seed(DemoPrescriptionSeeder::class);
        $this->seed(DemoPrescriptionSafetyReviewSeeder::class);
        $this->seed(DemoPrescriptionSafetyReviewSeeder::class);
        $this->assertDatabaseCount(self::TABLE, 1);
        $this->assertDatabaseHas(self::TABLE, ['review_status' => 'pending', 'reviewed_by' => null]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'prescription_safety_review.created']);
    }
}
