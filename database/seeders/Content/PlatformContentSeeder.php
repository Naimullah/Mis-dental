<?php

namespace Database\Seeders\Content;

use Database\Seeders\LocaleSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Step 7a: role display names (for roles already written by roles:sync) and the getting-started tutorial steps.
 * Idempotent. Run with: php artisan db:seed --class="Database\Seeders\Content\PlatformContentSeeder"
 */
class PlatformContentSeeder extends Seeder
{
    /** role code => [dari, pashto]; English comes from the role's own name. */
    private const ROLES = [
        'platform_admin' => ['مدیر پلتفرم', 'د پلیټفورم مدیر'],
        'clinic_admin' => ['مدیر اصلی کلینیک', 'د کلینیک اصلي مدیر'],
        'clinic_sub_admin' => ['معاون مدیر کلینیک', 'د کلینیک مرستیال مدیر'],
        'receptionist' => ['مسئول پذیرش', 'د استقبال مسؤل'],
        'dentist' => ['دندانپزشک', 'د غاښ ډاکټر'],
        'finance_cashier' => ['مالی / صندوقدار', 'مالي / صندوقدار'],
        'hr_manager' => ['مدیر منابع بشری', 'د بشري سرچینو مدیر'],
        'payroll_officer' => ['مسئول معاشات', 'د معاشاتو مسؤل'],
        'local_admin_management' => ['مدیریت ادمین محلی', 'د محلي اډمین مدیریت'],
    ];

    /** step_code => [sort, en title, en text, fa title, fa text, ps title, ps text] */
    private const STEPS = [
        'welcome' => [10, 'Welcome', 'Take a quick tour of the system.', 'خوش آمدید', 'یک گشت کوتاه در سیستم.', 'ښه راغلاست', 'په سیستم کې لنډ ګرځښت.'],
        'clinic.profile' => [20, 'Review your clinic profile', 'Check the clinic name, address and contacts.', 'مرور پروفایل کلینیک', 'نام، آدرس و تماس کلینیک را بررسی کنید.', 'د کلینیک پروفایل کتنه', 'د کلینیک نوم، پته او اړیکې وګورئ.'],
        'branch.hours' => [30, 'Set working hours', 'Define the weekly opening hours of your branch.', 'تنظیم ساعات کاری', 'ساعات کاری هفتگی شعبه را تعیین کنید.', 'د کار ساعتونه', 'د څانګې اونیز کاري ساعتونه وټاکئ.'],
        'patients.register' => [40, 'Register a patient', 'Add your first patient record.', 'ثبت مریض', 'اولین پرونده مریض را ثبت کنید.', 'د ناروغ ثبت', 'د لومړي ناروغ ریکارډ ثبت کړئ.'],
    ];

    public function run(): void
    {
        $this->call(LocaleSeeder::class);

        DB::transaction(function (): void {
            foreach (self::ROLES as $code => [$dari, $pashto]) {
                $role = DB::table('roles')->where('code', $code)->whereNull('clinic_id')->first();
                if ($role === null) {
                    continue; // roles are created by: php artisan roles:sync --apply
                }
                foreach (['en' => $role->name, 'fa-AF' => $dari, 'ps-AF' => $pashto] as $locale => $name) {
                    DB::table('role_translations')->insertOrIgnore([
                        'role_id' => $role->id, 'locale_code' => $locale, 'display_name' => $name,
                    ]);
                }
            }

            foreach (self::STEPS as $code => [$sort, $enTitle, $enText, $faTitle, $faText, $psTitle, $psText]) {
                $step = DB::table('tutorial_steps')->where('step_code', $code)->first();
                if ($step && $step->deleted_at !== null) {
                    continue;
                }
                $id = $step->id ?? DB::table('tutorial_steps')->insertGetId([
                    'step_code' => $code, 'sort_order' => $sort, 'applies_to_role' => '*', 'is_active' => true,
                ]);
                foreach (['en' => [$enTitle, $enText], 'fa-AF' => [$faTitle, $faText], 'ps-AF' => [$psTitle, $psText]] as $locale => [$title, $text]) {
                    $key = ['tutorial_step_id' => $id, 'locale_code' => $locale];
                    if (! DB::table('tutorial_step_translations')->where($key)->exists()) {
                        DB::table('tutorial_step_translations')->insert($key + ['title' => $title, 'description' => $text]);
                    }
                }
            }
        });
    }
}
