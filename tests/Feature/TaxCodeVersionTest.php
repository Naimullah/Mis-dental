<?php

namespace Tests\Feature;

use Database\Seeders\Reference\TaxCodeSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class TaxCodeVersionTest extends TestCase
{
    use RefreshDatabase;

    public function test_repeat_seed_reuses_versions_and_rejects_an_overlapping_interval(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->seed(TaxCodeSeeder::class);
        $versions = DB::table('tax_codes')->orderBy('id')->get()->all();
        $translations = DB::table('tax_code_translations')->count();
        $this->assertNotEmpty($versions);
        $this->seed(TaxCodeSeeder::class);
        $this->assertEquals($versions, DB::table('tax_codes')->orderBy('id')->get()->all());
        $this->assertSame($translations, DB::table('tax_code_translations')->count());

        $version = DB::table('tax_codes')->where(['country_code' => 'AF', 'code' => 'EXEMPT'])->sole();
        $conflict = (array) $version;
        unset($conflict['id']);
        $conflict['effective_from'] = '2021-01-01';
        $this->expectException(QueryException::class);
        DB::table('tax_codes')->insert($conflict);
    }
}
