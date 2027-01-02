<?php

namespace Database\Seeders\Reference;

use App\Models\Ingredients\Ingredient;
use App\Models\Medicines\Medicine;
use App\Models\Medicines\MedicineIngredient;
use App\Models\Users\User;
use App\Policies\MedicineIngredientPolicy;
use App\Services\Medicines\MedicineIngredientCatalog;
use Illuminate\Database\Seeder;
use RuntimeException;

final class DemoMedicineIngredientSeeder extends Seeder
{
    public function run(MedicineIngredientCatalog $catalog, MedicineIngredientPolicy $policy): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Synthetic ingredients require a demo environment.');
        }
        $owner = User::where('id', config('role-permissions.owner_user_id'))->first();
        if (! $owner || ! $policy->allows($owner, 'create')) {
            return;
        }
        foreach (['A', 'B'] as $suffix) {
            $code = 'DEMO-MED-'.$suffix;
            $medicine = Medicine::where('code', $code)->where('generic_name', 'Synthetic '.$code)->where('is_active', true)->first();
            $ingredient = Ingredient::where('name', 'Synthetic ingredient '.$suffix)->first();
            if ($medicine && $ingredient && ! MedicineIngredient::where('medicine_id', $medicine->id)
                ->where('ingredient_id', $ingredient->id)->exists()) {
                $catalog->change($owner, 'create', $medicine->id, $ingredient->id);
            }
        }
    }
}
