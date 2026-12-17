<?php

namespace Tests\Feature;

use App\Models\Departments\Department;
use App\Services\Clinics\Departments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClinicSearchNonAsciiTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_matches_names_with_non_ascii_capitals(): void
    {
        $this->ensureClinic(50);
        $department = new Department(['name' => 'Ärzte']);
        $department->clinic_id = 50;
        $department->save();

        $found = app(Departments::class)->paginate(null, ['q' => 'Ärz', 'state' => null, 'sort' => 'name', 'direction' => 'asc']);

        $this->assertSame(['Ärzte'], collect($found->items())->pluck('name')->all());
    }
}
