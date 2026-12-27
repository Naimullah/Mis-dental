<?php

namespace App\Policies;

use App\Models\Clinics\Clinic;
use App\Models\Finance\Expense;
use App\Models\Users\User;

final class ExpenseDocumentPolicy
{
    public function __construct(private readonly ExpensePolicy $expenses) {}

    /** @return array{view:list<int>, create:list<int>, update:list<int>} */
    public function access(?User $actor, Clinic $clinic): array
    {
        $branches = $this->expenses->access($actor, $clinic);
        $view = $branches['documents'];

        return [
            'view' => $view,
            'create' => array_values(array_intersect($view, $branches['document_create'])),
            'update' => array_values(array_intersect($view, $branches['document_update'])),
        ];
    }

    /** @param list<int> $branches */
    public function parentExpense(Clinic $clinic, int $id, array $branches, bool $lock = false): Expense
    {
        abort_if($branches === [], 403);
        $query = Expense::query()->where('clinic_id', $clinic->id)->whereIn('branch_id', $branches);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->findOrFail($id);
    }
}
