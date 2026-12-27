<?php

namespace Database\Seeders\Finance;

use App\Models\Clinics\Clinic;
use App\Models\Users\User;
use App\Policies\ExpensePolicy;
use App\Services\Finance\Expenses;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Opt-in demo. Only use existing authorized memberships and the audited workflow. */
final class ExpenseSeeder extends Seeder
{
    public function run(Expenses $service, ExpensePolicy $policy): void
    {
        if (! app()->environment(['local', 'testing']) || DB::getDriverName() !== 'sqlite') {
            return;
        }
        foreach (Clinic::query()->where('status', 'active')->cursor() as $clinic) {
            $category = DB::table('expense_categories')->where(['clinic_id' => $clinic->id, 'is_active' => true])->orderBy('id')->value('id');
            if (! $category || DB::table('expenses')->where('clinic_id', $clinic->id)->exists()) {
                continue;
            }
            $users = DB::table('user_branch_memberships')->where('clinic_id', $clinic->id)->distinct()->pluck('user_id');
            foreach (User::query()->whereIn('id', $users)->orderBy('id')->cursor() as $user) {
                $branches = $policy->access($user, $clinic)['create'];
                $branch = DB::table('clinic_branches')->where('clinic_id', $clinic->id)->whereIn('id', $branches)
                    ->whereIn('currency_code', DB::table('currencies')->where('is_active', true)->select('code'))->orderBy('id')->first();
                if ($branch) {
                    $service->create($user, $clinic, [
                        'branch_id' => $branch->id, 'category_id' => $category, 'title' => 'Demo office supplies',
                        'expense_no' => 'DEMO-001', 'expense_date' => today()->toDateString(),
                        'amount' => '100', 'currency_code' => $branch->currency_code,
                    ]);
                    break;
                }
            }
        }
    }
}
