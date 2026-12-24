<?php

namespace Database\Seeders\Finance;

use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\Finance\InventoryCategory;
use App\Models\Finance\InventoryCategoryTranslation;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class InventoryCategorySeeder extends Seeder
{
    public const CATEGORIES = [
        'CONSUMABLES' => 'Consumables',
        'INSTRUMENTS' => 'Instruments',
        'EQUIPMENT' => 'Equipment',
        'LAB_MATERIALS' => 'Laboratory materials',
        'PROTECTIVE_EQUIPMENT' => 'Protective equipment',
    ];

    /** Table 128 sample names (Dari and Pashto machine drafted), in the order en, fa-AF, ps-AF. */
    public const TRANSLATIONS = [
        'CONSUMABLES' => ['Consumables', 'مواد مصرفی', 'مصرفي توکي'],
        'INSTRUMENTS' => ['Instruments', 'آلات', 'آلات'],
        'EQUIPMENT' => ['Equipment', 'تجهیزات', 'تجهیزات'],
        'LAB_MATERIALS' => ['Laboratory materials', 'مواد لابراتوار', 'د لابراتوار توکي'],
        'PROTECTIVE_EQUIPMENT' => ['Protective equipment', 'وسایل محافظتی', 'ساتونکي وسایل'],
    ];

    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->warn('Inventory categories are seeded only in local and testing environments.');

            return;
        }

        DB::transaction(function () use ($audit): void {
            foreach (Clinic::query()->where('status', ClinicStatus::Active)->pluck('id') as $clinicId) {
                foreach (self::CATEGORIES as $code => $name) {
                    if (InventoryCategory::withTrashed()->where('clinic_id', $clinicId)->where('code', $code)->exists()) {
                        $this->translate($audit, $clinicId, $code);

                        continue;
                    }
                    $category = new InventoryCategory(['code' => $code, 'name' => $name]);
                    $category->clinic_id = $clinicId;
                    $category->save();
                    $audit->record('clinic.inventory_category_created', 'inventory_category', $category->id, source: 'console', clinicId: $clinicId);
                    $this->translate($audit, $clinicId, $code);
                }
            }
        });
    }

    /** Only languages the clinic enabled; an existing or removed translation is left as it is. */
    private function translate(AuditTrail $audit, int $clinicId, string $code): void
    {
        $category = InventoryCategory::withTrashed()->where('clinic_id', $clinicId)->where('code', $code)->sole();
        // An archived category is left alone.
        if ($category->trashed()) {
            return;
        }
        $enabled = DB::table('clinic_supported_locales')->where('clinic_id', $clinicId)->where('is_enabled', true)->pluck('locale_code')->all();

        foreach (['en', 'fa-AF', 'ps-AF'] as $index => $locale) {
            $exists = DB::table('inventory_category_translations')->where('category_id', $category->id)->where('locale_code', $locale)->exists();
            if ($exists || ! in_array($locale, $enabled, true)) {
                continue;
            }
            InventoryCategoryTranslation::query()->insert(['clinic_id' => $clinicId, 'category_id' => $category->id,
                'locale_code' => $locale, 'display_name' => self::TRANSLATIONS[$code][$index]]);
            $audit->record('clinic.inventory_category_translation_created', 'inventory_category_translation',
                $category->id.':'.$locale, source: 'console', clinicId: $clinicId);
        }
    }
}
