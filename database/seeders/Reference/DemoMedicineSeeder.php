<?php

namespace Database\Seeders\Reference;

use App\Models\Medicines\Medicine;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Medicines\MedicineCatalog;
use Illuminate\Database\Seeder;
use RuntimeException;

final class DemoMedicineSeeder extends Seeder
{
    public function run(MedicineCatalog $catalog): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Synthetic medicines require a demo environment.');
        }
        $owner = User::where('id', config('role-permissions.owner_user_id'))->first();
        if (! $owner || ! $owner->can(Permission::CREATE_MEDICINES)) {
            return;
        }
        foreach (['DEMO-MED-A', 'DEMO-MED-B'] as $code) {
            if (! Medicine::withTrashed()->where('code', $code)->exists()) {
                $catalog->change($owner, 'create', null, ['code' => $code, 'generic_name' => 'Synthetic '.$code, 'is_active' => true]);
            }
        }
    }
}
