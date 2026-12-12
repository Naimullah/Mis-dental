<?php

namespace App\Models\Relations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends BelongsTo<TRelatedModel, TDeclaringModel>
 */
final class BelongsToClinicRecord extends BelongsTo
{
    public function addConstraints(): void
    {
        parent::addConstraints();

        if (static::$constraints) {
            $this->query->where($this->related->qualifyColumn('clinic_id'), $this->child->clinic_id);
        }
    }

    public function addEagerConstraints(array $models): void
    {
        $idsByClinic = [];
        foreach ($models as $model) {
            $id = $this->getForeignKeyFrom($model);
            if ($id !== null && $model->clinic_id !== null) {
                $idsByClinic[$model->clinic_id][] = $id;
            }
        }

        if ($idsByClinic === []) {
            $this->eagerKeysWereEmpty = true;

            return;
        }

        $clinic = $this->related->qualifyColumn('clinic_id');
        $owner = $this->getQualifiedOwnerKeyName();
        $this->query->where(function (Builder $scope) use ($idsByClinic, $clinic, $owner): void {
            foreach ($idsByClinic as $clinicId => $ids) {
                $scope->orWhere(fn (Builder $pair) => $pair->where($clinic, $clinicId)->whereIntegerInRaw($owner, $ids));
            }
        });
    }

    public function match(array $models, Collection $results, $relation): array
    {
        $byClinicAndId = [];
        foreach ($results as $result) {
            $byClinicAndId[$result->clinic_id][$this->getRelatedKeyFrom($result)] = $result;
        }
        foreach ($models as $model) {
            $related = $byClinicAndId[$model->clinic_id][$this->getForeignKeyFrom($model)] ?? null;
            if ($related !== null) {
                $model->setRelation($relation, $related);
            }
        }

        return $models;
    }

    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*']): Builder
    {
        return parent::getRelationExistenceQuery($query, $parentQuery, $columns)->whereColumn(
            $query->qualifyColumn('clinic_id'),
            $parentQuery->qualifyColumn('clinic_id'),
        );
    }

    public function associate($model)
    {
        if ($model instanceof Model && ($this->child->clinic_id === null || (int) $model->clinic_id !== $this->child->clinic_id)) {
            throw new LogicException('Cannot associate a record from another clinic.');
        }

        return parent::associate($model);
    }
}
