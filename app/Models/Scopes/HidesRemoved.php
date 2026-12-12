<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Soft delete for translations. Their keys are composite, so Eloquent's SoftDeletes trait cannot
 * serve them: removed rows are hidden, and delete() on a query marks rows instead of erasing them.
 */
class HidesRemoved implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $builder->whereNull($model->qualifyColumn('deleted_at'));
    }

    public function extend(Builder $builder): void
    {
        $builder->onDelete(fn (Builder $query): int => $query->toBase()->update(['deleted_at' => now()]));
    }
}
