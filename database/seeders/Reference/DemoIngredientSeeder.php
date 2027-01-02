<?php

namespace Database\Seeders\Reference;

use App\Models\Ingredients\Ingredient;
use App\Models\Users\User;
use App\Policies\IngredientPolicy;
use App\Services\Ingredients\IngredientCatalog;
use Illuminate\Database\Seeder;
use RuntimeException;

final class DemoIngredientSeeder extends Seeder
{
    public function run(IngredientCatalog $catalog, IngredientPolicy $policy): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Synthetic ingredients require a demo environment.');
        }
        $owner = User::where('id', config('role-permissions.owner_user_id'))->first();
        if (! $owner || ! $policy->allows($owner, 'create')) {
            return;
        }
        foreach (['Synthetic ingredient A', 'Synthetic ingredient B'] as $name) {
            if (! Ingredient::withTrashed()->where('name', $name)->exists()) {
                $catalog->change($owner, 'create', null, $name);
            }
        }
    }
}
