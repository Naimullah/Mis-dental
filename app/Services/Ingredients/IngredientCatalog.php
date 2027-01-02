<?php

namespace App\Services\Ingredients;

use App\Models\Ingredients\Ingredient;
use App\Models\Users\User;
use App\Policies\IngredientPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class IngredientCatalog
{
    public function __construct(private readonly IngredientPolicy $policy, private readonly AuditTrail $audit) {}

    public function change(User $actor, string $action, ?int $id, ?string $name = null): Ingredient
    {
        try {
            return DB::transaction(function () use ($actor, $action, $id, $name): Ingredient {
                abort_unless($this->policy->allows($actor, $action), 403);
                $event = match ($action) {
                    'create' => 'created', 'update' => 'updated', 'delete' => 'archived', 'restore' => 'restored',
                    default => abort(403),
                };
                $row = match ($action) {
                    'create' => new Ingredient,
                    'restore' => Ingredient::onlyTrashed()->lockForUpdate()->findOrFail($id),
                    default => Ingredient::lockForUpdate()->findOrFail($id),
                };

                if ($action === 'delete' || $action === 'restore') {
                    $this->checkRetention($row, $action);
                    if ($action === 'restore') {
                        $this->checkName($row->name, $row);
                    }
                    $field = 'deleted_at';
                    $old = $row->getRawOriginal($field);
                    $saved = $action === 'delete' ? $row->delete() : $row->restore();
                } else {
                    if ($name === null) {
                        throw ValidationException::withMessages(['name' => __('Enter an ingredient name of up to 180 characters.')]);
                    }
                    $field = 'name';
                    $old = $row->getRawOriginal($field);
                    if ($old === $name) {
                        return $row;
                    }
                    $this->checkName($name, $row);
                    $row->name = $name;
                    $saved = $row->save();
                }
                if (! $saved) {
                    throw new RuntimeException('Ingredient change failed.');
                }
                $log = $this->audit->record('ingredient.'.$event, 'ingredient', $row->id, $actor);
                $this->audit->recordChanges($log, [$field => [$old, $row->getAttributes()[$field] ?? null]]);

                return $row;
            }, 3);
        } catch (QueryException $error) {
            if (str_contains($error->getMessage(), 'Ingredient name already reserved')
                || str_contains($error->getMessage(), 'UNIQUE constraint failed: ingredients.name')) {
                $this->reserved();
            }
            throw $error;
        }
    }

    private function checkName(string $name, Ingredient $row): void
    {
        $query = Ingredient::withTrashed()->where('name', $name);
        if ($row->exists) {
            $query->whereKeyNot($row->id);
        }
        if ($query->exists()) {
            $this->reserved();
        }
    }

    private function reserved(): never
    {
        throw ValidationException::withMessages(['name' => __('This ingredient name is already reserved.')]);
    }

    private function checkRetention(Ingredient $row, string $action): void
    {
        if (in_array($row->id, config()->array('ingredients.protected_ids'), true)) {
            throw ValidationException::withMessages(['ingredient' => __('This ingredient is protected.')]);
        }
        if ($action === 'delete' && (! Schema::hasColumns('medicine_ingredients', ['medicine_id', 'ingredient_id', 'deleted_at'])
            || DB::table('medicine_ingredients')->where('ingredient_id', $row->id)->whereNull('deleted_at')->exists())) {
            throw ValidationException::withMessages(['ingredient' => __('This ingredient may still be in use.')]);
        }
    }
}
