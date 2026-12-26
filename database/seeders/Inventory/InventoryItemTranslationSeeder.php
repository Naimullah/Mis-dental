<?php

namespace Database\Seeders\Inventory;

use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\InventoryItem;
use App\Services\Audit\AuditTrail;
use App\Services\Inventory\InventoryItemTranslations;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Sample Dari and Pashto names for the six demo SKUs. Never overwrite or restore an existing row. */
final class InventoryItemTranslationSeeder extends Seeder
{
    private const NAMES = [
        'GLOVE-M' => ['دستکش معاینه، اندازه متوسط', 'د معاینې دستکشې، منځنۍ اندازه'],
        'MASK-SURG' => ['ماسک جراحی', 'د جراحۍ ماسکونه'],
        'ANES-LIDO' => ['کارتریج بی‌حسی لیدوکائین', 'د لیدوکایین د بې‌حسۍ کارتریجونه'],
        'COMP-A2' => ['رزین کامپوزیت، رنگ A2', 'کامپوزیټ رال، A2 رنګ'],
        'MIRROR' => ['آینه دهان', 'د خولې هنداره'],
        'ALGINATE' => ['مواد قالب‌گیری آلژینات', 'د قالب اخیستلو الژینات مواد'],
    ];

    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        DB::transaction(function () use ($audit): void {
            foreach (Clinic::query()->where('status', ClinicStatus::Active)->pluck('id') as $clinic) {
                $enabled = InventoryItemTranslations::languages($clinic)->pluck('locales.code');
                $items = InventoryItem::query()->where('clinic_id', $clinic)->whereIn('sku', array_keys(self::NAMES))->lockForUpdate()->get();
                foreach ($items as $item) {
                    if ($item->name !== InventoryItemSeeder::ITEMS[$item->sku][0]) {
                        continue;
                    }
                    foreach (['fa-AF', 'ps-AF'] as $i => $locale) {
                        $key = ['clinic_id' => $clinic, 'item_id' => $item->id, 'locale_code' => $locale];
                        if (! $enabled->contains($locale) || DB::table('inventory_item_translations')->where($key)->exists()) {
                            continue;
                        }
                        $name = self::NAMES[$item->sku][$i];
                        DB::table('inventory_item_translations')->insert([...$key, 'display_name' => $name]);
                        $log = $audit->record('clinic.inventory_item_translation_created', 'inventory_item_translation',
                            $item->id.':'.$locale, source: 'console', clinicId: $clinic, scope: 'clinic');
                        $audit->recordChanges($log, ['display_name' => [null, $name]]);
                    }
                }
            }
        });
    }
}
