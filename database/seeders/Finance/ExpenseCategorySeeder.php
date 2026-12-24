<?php

namespace Database\Seeders\Finance;

use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\Finance\ExpenseCategory;
use App\Models\Finance\ExpenseCategoryTranslation;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Table 115 starter categories for each active demo clinic, English names only. Local and testing only; existing
 * codes are left as they are and each insert is audited.
 */
class ExpenseCategorySeeder extends Seeder
{
    public const CATEGORIES = [
        'RENT' => 'Rent',
        'UTILITIES' => 'Utilities',
        'DENTAL_SUPPLIES' => 'Dental supplies',
        'LABORATORY_FEES' => 'Laboratory fees',
        'EQUIPMENT_MAINTENANCE' => 'Equipment maintenance',
        'MARKETING' => 'Marketing',
        'OFFICE_EXPENSES' => 'Office expenses',
        'OTHER' => 'Other',
    ];

    /** Table 120 sample names (machine drafted), in the order fa-AF, ps-AF. */
    public const TRANSLATIONS = [
        'RENT' => ['کرایه', 'کرایه'],
        'UTILITIES' => ['خدمات عمومی', 'عام خدمتونه'],
        'DENTAL_SUPPLIES' => ['مواد دندانی', 'د غاښونو توکي'],
        'LABORATORY_FEES' => ['فیس لابراتوار', 'د لابراتوار فیس'],
        'EQUIPMENT_MAINTENANCE' => ['حفظ و مراقبت تجهیزات', 'د وسایلو ساتنه'],
        'MARKETING' => ['بازاریابی', 'بازارموندنه'],
        'OFFICE_EXPENSES' => ['مصارف دفتر', 'د دفتر لګښتونه'],
        'OTHER' => ['متفرقه', 'نور'],
    ];

    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->warn('Expense categories are seeded only in local and testing environments.');

            return;
        }

        DB::transaction(function () use ($audit): void {
            foreach (Clinic::query()->where('status', ClinicStatus::Active)->pluck('id') as $clinic) {
                foreach (self::CATEGORIES as $code => $name) {
                    if (ExpenseCategory::query()->where('clinic_id', $clinic)->where('code', $code)->exists()) {
                        $this->translate($audit, $clinic, $code);

                        continue;
                    }
                    $category = new ExpenseCategory(['code' => $code, 'name' => $name]);
                    $category->clinic_id = $clinic;
                    $category->save();
                    $audit->record('clinic.expense_category_created', 'expense_category', $category->id, source: 'console', clinicId: $clinic);
                    $this->translate($audit, $clinic, $code);
                }
            }
        });
    }

    /** Only languages the clinic enabled; an existing or removed translation is left as it is. */
    private function translate(AuditTrail $audit, int $clinic, string $code): void
    {
        $category = ExpenseCategory::query()->where('clinic_id', $clinic)->where('code', $code)->sole();
        $enabled = DB::table('clinic_supported_locales')->where('clinic_id', $clinic)->where('is_enabled', true)->pluck('locale_code')->all();

        foreach (['fa-AF', 'ps-AF'] as $index => $locale) {
            $exists = DB::table('expense_category_translations')->where('category_id', $category->id)->where('locale_code', $locale)->exists();
            if ($exists || ! in_array($locale, $enabled, true)) {
                continue;
            }
            ExpenseCategoryTranslation::query()->insert(['clinic_id' => $clinic, 'category_id' => $category->id,
                'locale_code' => $locale, 'display_name' => self::TRANSLATIONS[$code][$index]]);
            $audit->record('clinic.expense_category_translation_created', 'expense_category_translation',
                $category->id.':'.$locale, source: 'console', clinicId: $clinic);
        }
    }
}
