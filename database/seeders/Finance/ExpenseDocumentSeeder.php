<?php

namespace Database\Seeders\Finance;

use App\Enums\ExpenseDocumentType;
use App\Models\Clinics\Clinic;
use App\Models\Finance\Expense;
use App\Models\Users\User;
use App\Policies\ExpenseDocumentPolicy;
use App\Services\Finance\ExpenseDocuments;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** Opt-in single synthetic attachment per clinic, using existing grants only. */
final class ExpenseDocumentSeeder extends Seeder
{
    public function run(ExpenseDocumentPolicy $policy, ExpenseDocuments $documents): void
    {
        if (! app()->environment(['local', 'testing']) || DB::getDriverName() !== 'sqlite') {
            return;
        }

        foreach (Clinic::query()->where('status', 'active')->cursor() as $clinic) {
            if (DB::table('expense_documents')->where('clinic_id', $clinic->id)->exists()) {
                continue;
            }
            $members = DB::table('user_branch_memberships')->where('clinic_id', $clinic->id)->select('user_id');
            foreach (User::query()->whereIn('id', $members)->orderBy('id')->cursor() as $actor) {
                $branches = $policy->access($actor, $clinic)['create'];
                $expense = Expense::query()->where('clinic_id', $clinic->id)->whereIn('branch_id', $branches)
                    ->where('expense_no', 'DEMO-001')->first();
                if ($expense) {
                    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
                    $file = UploadedFile::fake()->createWithContent('demo.png', $png);
                    $documents->upload($actor, $clinic, $expense->id, ExpenseDocumentType::Other, $file);
                    break;
                }
            }
        }
    }
}
