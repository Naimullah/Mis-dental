<?php

namespace App\Services\Medicines;

use App\Models\Ingredients\Ingredient;
use App\Models\Medicines\Medicine;
use App\Models\Users\User;
use App\Policies\MedicineIngredientPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class MedicineIngredientCatalog
{
    public function __construct(private MedicineIngredientPolicy $policy, private AuditTrail $audit) {}

    public static function version(int $medicine, int $ingredient, ?string $deleted, int $revision): string
    {
        return hash('sha256', "$medicine:$ingredient:$deleted:$revision");
    }

    public function change(User $actor, string $action, int $medicine, int $ingredient,
        ?string $version = null, ?int $replacement = null): void
    {
        DB::transaction(function () use ($actor, $action, $medicine, $ingredient, $version, $replacement): void {
            abort_unless($action !== 'view' && $this->policy->allows($actor, $action), 403);
            $pair = ['medicine_id' => $medicine, 'ingredient_id' => $ingredient];
            $key = "$medicine:$ingredient";
            $link = DB::table('medicine_ingredients')->where($pair);
            // Keep first()'s limit off the update. SQLite limited updates require a rowid.
            $row = (clone $link)->lockForUpdate()->first();
            if ($action === 'create') {
                $this->insert($actor, $medicine, $ingredient);
                return;
            }

            $revision = DB::table('audit_logs')->where('entity_type', 'medicine_ingredient')->where('entity_id', $key)->count();
            $restore = $action === 'restore';
            if (! $row || $restore !== ($row->deleted_at !== null)
                || $version !== self::version($medicine, $ingredient, $row->deleted_at, $revision)) {
                throw ValidationException::withMessages(['link' => __('This link changed. Refresh and try again.')]);
            }
            if ($restore) {
                $this->eligible($medicine, $ingredient);
                if ($link->where('deleted_at', $row->deleted_at)->update(['deleted_at' => null]) !== 1) {
                    throw ValidationException::withMessages(['link' => __('This link changed. Refresh and try again.')]);
                }
                $this->audit->record('medicine_ingredient.restored', 'medicine_ingredient', $key, $actor);
                return;
            }

            if ($link->whereNull('deleted_at')->update(['deleted_at' => now()->utc()]) !== 1) {
                throw ValidationException::withMessages(['link' => __('This link changed. Refresh and try again.')]);
            }
            $event = $this->audit->record('medicine_ingredient.removed', 'medicine_ingredient', $key, $actor);
            if ($action === 'replace') {
                $this->insert($actor, $medicine, (int) $replacement, $ingredient);
                $this->audit->recordChanges($event, ['replacement_id' => [null, (string) $replacement]]);
            }
        }, 3);
    }

    private function insert(User $actor, int $medicine, int $ingredient, ?int $previous = null): void
    {
        $this->eligible($medicine, $ingredient);
        $pair = ['medicine_id' => $medicine, 'ingredient_id' => $ingredient];
        if (DB::table('medicine_ingredients')->where($pair)->exists()) {
            throw ValidationException::withMessages(['link' => __('This pair already exists. Check current and removed links.')]);
        }
        DB::table('medicine_ingredients')->insert($pair);
        $event = $this->audit->record('medicine_ingredient.created', 'medicine_ingredient', "$medicine:$ingredient", $actor);
        if ($previous !== null) {
            $this->audit->recordChanges($event, ['previous_id' => [null, (string) $previous]]);
        }
    }

    private function eligible(int $medicine, int $ingredient): void
    {
        if (! Medicine::whereKey($medicine)->where('is_active', true)->exists() || ! Ingredient::whereKey($ingredient)->exists()) {
            throw ValidationException::withMessages(['link' => __('Choose an active medicine and an available ingredient.')]);
        }
    }
}
