<?php

namespace Tests\Feature;

use Database\Seeders\Reference\CurrencyCatalogSeeder;
use Database\Seeders\Reference\CurrencyFallbackSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CurrencyFallbackTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_repairs_only_active_english_placeholders(): void
    {
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->seed(CurrencyCatalogSeeder::class);
        $rows = DB::table('currency_translations')->whereIn('currency_code', ['LSL', 'SVC', 'ZWG']);
        $this->assertSame(9, $rows->count());
        foreach ((clone $rows)->where('locale_code', '!=', 'en')->get() as $row) {
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $row->display_name);
        }

        $svc = (clone $rows)->where('currency_code', 'SVC');
        (clone $svc)->where('locale_code', 'fa-AF')->update(['display_name' => 'Custom']);
        (clone $svc)->where('locale_code', 'ps-AF')->update(['display_name' => 'Salvadoran Colón', 'deleted_at' => now()]);
        (clone $rows)->where('currency_code', 'ZWG')->update(['display_name' => 'Zimbabwean Gold']);
        $this->seed(CurrencyFallbackSeeder::class);
        $this->seed(CurrencyFallbackSeeder::class);

        $this->assertSame('Custom', (clone $svc)->where('locale_code', 'fa-AF')->value('display_name'));
        $this->assertSame('Salvadoran Colón', (clone $svc)->whereNotNull('deleted_at')->value('display_name'));
        $gold = (clone $rows)->where('currency_code', 'ZWG')->pluck('display_name', 'locale_code');
        $this->assertSame('Zimbabwean Gold', $gold['en']);
        $this->assertSame('طلای زیمبابوه', $gold['fa-AF']);
        $this->assertSame('د زیمبابوې سره زر', $gold['ps-AF']);
    }
}
