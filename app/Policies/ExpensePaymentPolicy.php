<?php

namespace App\Policies;

use App\Models\Clinics\Clinic;
use App\Models\Finance\Expense;
use App\Models\Users\User;

/** Branch scoped, on top of viewing the expense. Cancelling uses the reverse permission. */
final class ExpensePaymentPolicy
{
    public function __construct(private readonly ExpensePolicy $expenses) {}

    /** @return array{view:list<int>, create:list<int>, update:list<int>, post:list<int>, reverse:list<int>} */
    public function access(?User $actor, Clinic $clinic): array
    {
        $branches = $this->expenses->access($actor, $clinic);
        $view = $branches['payments'];

        return [
            'view' => $view,
            'create' => array_values(array_intersect($view, $branches['payment_create'])),
            'update' => array_values(array_intersect($view, $branches['payment_update'])),
            'post' => array_values(array_intersect($view, $branches['payment_post'])),
            'reverse' => array_values(array_intersect($view, $branches['payment_reverse'])),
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
