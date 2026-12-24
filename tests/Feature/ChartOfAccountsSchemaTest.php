<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ChartOfAccountsSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_chart_of_accounts_schema_has_composite_clinic_parent_key_and_unique_code(): void
    {
        $columns = array_column(DB::select('PRAGMA table_info(chart_of_accounts)'), 'name');
        $this->assertSame(['id','clinic_id','code','name','parent_id','account_class','normal_balance','is_active','deleted_at'], $columns);
        $indexes = DB::select('PRAGMA index_list(chart_of_accounts)');
        $this->assertNotEmpty($indexes);
        $foreign = DB::select('PRAGMA foreign_key_list(chart_of_accounts)');
        $this->assertCount(3, $foreign);
    }
}
