<?php

namespace Tests\Feature;

use App\Http\Requests\Patients\StorePatientRequest;
use App\Http\Requests\Patients\UpdatePatientRequest;
use Database\Seeders\GenderSeeder;
use Database\Seeders\LocaleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PatientRequestValidationTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertEmpty(DB::connection()->getConfig('url'));
        $this->assertSame('', DB::selectOne('PRAGMA database_list')->file);
        $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);
    }

    public function test_patient_write_requests_use_allowlisted_fields_active_references_and_precision(): void
    {
        Route::post('/test/patient-validation', fn (StorePatientRequest $request) => response()->noContent());
        Route::put('/test/patient-validation', fn (UpdatePatientRequest $request) => response()->noContent());
        $url = '/test/patient-validation';
        $this->seed(GenderSeeder::class);
        DB::table('genders')->where('code', 'unknown')->update(['is_active' => false]);

        $base = ['first_name' => 'نمونه', 'last_name' => 'ازمایښت'];
        $this->postJson($url, $base + ['birth_date_precision' => 'unknown', 'gender_code' => 'female'])->assertNoContent();
        $this->postJson($url, $base + ['birth_date_precision' => 'month', 'birth_date' => '2000-07-01'])->assertNoContent();
        $this->postJson($url, $base + ['birth_date_precision' => 'year', 'birth_date' => '2000-01-01'])->assertNoContent();
        $this->postJson($url, $base + ['birth_date_precision' => 'exact', 'birth_date' => '2000-12-31'])->assertNoContent();
        $this->postJson($url, $base + ['birth_date_precision' => 'unknown', 'gender_code' => 'unknown'])
            ->assertUnprocessable()->assertJsonValidationErrors('gender_code');
        $this->postJson($url, $base + ['birth_date_precision' => 'year', 'birth_date' => '2000-03-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('birth_date');
        $this->postJson($url, $base + ['birth_date_precision' => 'exact', 'birth_date' => now('UTC')->addDay()->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('birth_date');
        $this->postJson($url, $base + ['birth_date_precision' => 'unknown', 'clinic_id' => 50, 'patient_no' => 'PT-000001'])
            ->assertUnprocessable()->assertJsonValidationErrors('request');
        $this->putJson($url, ['occupation' => 'Synthetic'])->assertNoContent();
        $this->putJson($url, ['birth_date' => null, 'birth_date_precision' => 'unknown'])->assertNoContent();
        $this->putJson($url, ['birth_date_precision' => 'unknown'])->assertUnprocessable()->assertJsonValidationErrors('birth_date_precision');
        $this->putJson($url, ['status' => 'deceased', 'updated_by' => 19])->assertUnprocessable()->assertJsonValidationErrors('request');
        $this->assertDatabaseCount('patients', 0);
    }
public function test_required_patient_fields_and_maximum_lengths(): void
{
    Route::post(
        '/test/patient-validation',
        fn (StorePatientRequest $request) => response()->noContent()
    );

    $url = '/test/patient-validation';

    $this->postJson($url, [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'first_name',
            'last_name',
            'birth_date_precision',
        ]);

    $this->postJson($url, [
        'first_name' => '   ',
        'last_name' => '',
        'birth_date_precision' => 'unknown',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'first_name',
            'last_name',
        ]);

    $this->postJson($url, [
        'first_name' => str_repeat('A', 181),
        'last_name' => str_repeat('B', 181),
        'father_name' => str_repeat('C', 181),
        'occupation' => str_repeat('D', 161),
        'birth_date_precision' => 'unknown',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'first_name',
            'last_name',
            'father_name',
            'occupation',
        ]);

    $this->postJson($url, [
        'first_name' => str_repeat('A', 180),
        'last_name' => str_repeat('B', 180),
        'father_name' => str_repeat('C', 180),
        'occupation' => str_repeat('D', 160),
        'birth_date_precision' => 'unknown',
    ])->assertNoContent();
}

public function test_patient_blood_group_validation(): void
{
    Route::post(
        '/test/patient-validation',
        fn (StorePatientRequest $request) => response()->noContent()
    );

    $url = '/test/patient-validation';

    $base = [
        'first_name' => 'Synthetic',
        'last_name' => 'Patient',
        'birth_date_precision' => 'unknown',
    ];

    foreach ([
        'A+', 'A-', 'B+', 'B-',
        'AB+', 'AB-', 'O+', 'O-', null,
    ] as $bloodGroup) {
        $this->postJson($url, $base + [
            'blood_group' => $bloodGroup,
        ])->assertNoContent();
    }

    foreach (['C+', 'AB', 'invalid'] as $bloodGroup) {
        $this->postJson($url, $base + [
            'blood_group' => $bloodGroup,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('blood_group');
    }
}

public function test_patient_names_support_safe_unicode(): void
{
    Route::post(
        '/test/patient-validation',
        fn (StorePatientRequest $request) => response()->noContent()
    );

    $url = '/test/patient-validation';

    foreach ([
        ['Ahmad', 'Rahimi'],
        ['احمد', 'رحیمی'],
        ['محمد', 'ازمایښت'],
    ] as [$firstName, $lastName]) {
        $this->postJson($url, [
            'first_name' => $firstName,
            'last_name' => $lastName,
            'birth_date_precision' => 'unknown',
        ])->assertNoContent();
    }

    foreach ([
        "Ahmad\u{0001}",
        "Ahmad\u{202E}",
        "Ahmad\u{2066}",
    ] as $unsafeName) {
        $this->postJson($url, [
            'first_name' => $unsafeName,
            'last_name' => 'Synthetic',
            'birth_date_precision' => 'unknown',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('first_name');
    }
}

public function test_patient_identity_and_actor_fields_are_rejected(): void
{
    Route::post(
        '/test/patient-validation',
        fn (StorePatientRequest $request) => response()->noContent()
    );

    Route::put(
        '/test/patient-validation',
        fn (UpdatePatientRequest $request) => response()->noContent()
    );

    $url = '/test/patient-validation';

    $base = [
        'first_name' => 'Synthetic',
        'last_name' => 'Patient',
        'birth_date_precision' => 'unknown',
    ];

    $protectedFields = [
        'id' => 1,
        'clinic_id' => 1,
        'patient_no' => 'PT-000001',
        'registered_at_branch_id' => 1,
        'created_by' => 1,
        'updated_by' => 1,
        'status' => 'deceased',
        'created_at' => '2026-01-01',
        'updated_at' => '2026-01-01',
    ];

    foreach ($protectedFields as $field => $value) {
        $this->postJson($url, $base + [
            $field => $value,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('request');

        $this->putJson($url, [
            $field => $value,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('request');
    }

    $this->assertDatabaseCount('patients', 0);
}
public function test_patient_preferred_locale_validation(): void
{
    Route::post(
        '/test/patient-validation',
        fn (StorePatientRequest $request) => response()->noContent()
    );

    Route::put(
        '/test/patient-validation',
        fn (UpdatePatientRequest $request) => response()->noContent()
    );

    $url = '/test/patient-validation';

    $this->seed(LocaleSeeder::class);

    $base = [
        'first_name' => 'Synthetic',
        'last_name' => 'Patient',
        'birth_date_precision' => 'unknown',
    ];

    // Verify active locale acceptance.
    foreach (['en', 'fa-AF', 'ps-AF'] as $locale) {
        $this->postJson($url, $base + [
            'preferred_locale_code' => $locale,
        ])->assertNoContent();

        $this->putJson($url, [
            'preferred_locale_code' => $locale,
        ])->assertNoContent();
    }

    // Verify nullable locale.
    $this->postJson($url, $base + [
        'preferred_locale_code' => null,
    ])->assertNoContent();

    $this->putJson($url, [
        'preferred_locale_code' => null,
    ])->assertNoContent();

    // Verify omitted locale.
    $this->postJson($url, $base)
        ->assertNoContent();

    // Verify nonexistent and invalid locales.
    foreach ([
        'nonexistent',
        str_repeat('A', 21),
        123,
        ['en'],
    ] as $locale) {
        $this->postJson($url, $base + [
            'preferred_locale_code' => $locale,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(
                'preferred_locale_code'
            );

        $this->putJson($url, [
            'preferred_locale_code' => $locale,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(
                'preferred_locale_code'
            );
    }

    // Deactivate Pashto in the disposable test database.
    DB::table('locales')
        ->where('code', 'ps-AF')
        ->update(['is_active' => false]);

    // Verify inactive locale rejection.
    $this->postJson($url, $base + [
        'preferred_locale_code' => 'ps-AF',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(
            'preferred_locale_code'
        );

    $this->putJson($url, [
        'preferred_locale_code' => 'ps-AF',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(
            'preferred_locale_code'
        );

    // Other active locales remain selectable.
    $this->putJson($url, [
        'preferred_locale_code' => 'en',
    ])->assertNoContent();

    $this->assertDatabaseCount('patients', 0);
}
}
