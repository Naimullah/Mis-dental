<?php

namespace App\Services\Finance;

use App\Models\Clinics\Clinic;
use App\Models\Finance\ExpenseCategory;
use App\Models\Finance\ExpenseCategoryTranslation;
use App\Models\Scopes\HidesRemoved;
use App\Models\Users\User;
use App\Policies\ExpenseCategoryPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Table 115: create, rename, activate and deactivate one clinic's expense categories. Every query is limited to
 * the clinic; each change and its audit record share a transaction.
 */
class ExpenseCategories
{
    public function __construct(private readonly ExpenseCategoryPolicy $policy, private readonly AuditTrail $audit) {}

    /** @param array<string, string|null> $translations language => name; table 120 */
    public function create(User $actor, Clinic $clinic, string $code, string $name, array $translations = []): void
    {
        $this->policy->authorize($actor, $clinic, 'create');

        $taken = ExpenseCategory::query()->where('clinic_id', $clinic->id)->where('code', $code)->value('id');
        if ($taken !== null) {
            $this->refuse($actor, $clinic, (int) $taken, __('This clinic already has that category code.'));
        }

        try {
            DB::transaction(function () use ($actor, $clinic, $code, $name, $translations): void {
                $category = new ExpenseCategory(['code' => $code, 'name' => $name]);
                $category->clinic_id = $clinic->id;
                $this->persist($category);
                $this->record($actor, $category, 'created', ['code' => [null, $code], 'name' => [null, $name]]);
                $this->translate($actor, $category, $translations);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => __('This clinic already has that category code.')]);
        }
    }

    /** @param array<string, string|null> $translations a language left out is not touched; an empty name removes it */
    public function rename(User $actor, Clinic $clinic, int $id, string $name, ?string $code = null, array $translations = []): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        $current = $this->scoped($clinic)->findOrFail($id);
        if ($code !== null && $code !== $current->code) {
            $this->refuse($actor, $clinic, $id, __('A category code cannot be changed.'));
        }

        DB::transaction(function () use ($actor, $clinic, $id, $name, $translations): void {
            $category = $this->scoped($clinic)->lockForUpdate()->findOrFail($id);
            if ($category->name !== $name) {
                $old = $category->name;
                $category->name = $name;
                $this->persist($category);
                $this->record($actor, $category, 'updated', ['name' => [$old, $name]]);
            }
            $this->translate($actor, $category, $translations);
        });
    }

    public function setActive(User $actor, Clinic $clinic, int $id, bool $active): void
    {
        $this->policy->authorize($actor, $clinic, 'update');

        DB::transaction(function () use ($actor, $clinic, $id, $active): void {
            $category = $this->scoped($clinic)->lockForUpdate()->findOrFail($id);
            if ($category->is_active === $active) {
                return;
            }
            $category->is_active = $active;
            $this->persist($category);
            $this->record($actor, $category, $active ? 'activated' : 'deactivated', ['is_active' => [$active ? '0' : '1', $active ? '1' : '0']]);
        });
    }

    /**
     * Table 120, inside the caller's transaction and on a category already proved to be the clinic's.
     *
     * @param  array<string, string|null>  $translations
     */
    private function translate(User $actor, ExpenseCategory $category, array $translations): void
    {
        if ($translations === []) {
            return;
        }
        $enabled = DB::table('clinic_supported_locales')->where('clinic_id', $category->clinic_id)->where('is_enabled', true)->pluck('locale_code')->all();

        foreach ($translations as $locale => $name) {
            if (! in_array($locale, $enabled, true)) {
                throw ValidationException::withMessages(["translations.$locale" => __('Choose a language enabled for this clinic.')]);
            }
            $rows = fn () => ExpenseCategoryTranslation::query()->withoutGlobalScope(HidesRemoved::class)
                ->where('clinic_id', $category->clinic_id)->where('category_id', $category->id)->where('locale_code', $locale);
            $row = $rows()->lockForUpdate()->first();
            $old = $row !== null && $row->deleted_at === null ? $row->display_name : null;
            $new = $name === null || $name === '' ? null : $name;
            if ($old === $new) {
                continue;
            }

            if ($new === null) {
                $rows()->update(['deleted_at' => now()]);
            } elseif ($row !== null) {
                $rows()->update(['display_name' => $new, 'deleted_at' => null]);
            } else {
                ExpenseCategoryTranslation::query()->insert(['clinic_id' => $category->clinic_id, 'category_id' => $category->id,
                    'locale_code' => $locale, 'display_name' => $new]);
            }

            $event = $new === null ? 'removed' : ($old === null ? 'created' : 'updated');
            $log = $this->audit->record('clinic.expense_category_translation_'.$event, 'expense_category_translation',
                $category->id.':'.$locale, $actor, clinicId: $category->clinic_id);
            $this->audit->recordChanges($log, ['display_name' => [$old, $new]]);
        }
    }

    /** @return Builder<ExpenseCategory> */
    private function scoped(Clinic $clinic): Builder
    {
        return ExpenseCategory::query()->where('clinic_id', $clinic->id);
    }

    private function persist(ExpenseCategory $category): void
    {
        if (! $category->save()) {
            throw new RuntimeException('The expense category write was cancelled.');
        }
    }

    /** @param array<string, array{0: string|null, 1: string|null}> $changes */
    private function record(User $actor, ExpenseCategory $category, string $event, array $changes): void
    {
        $log = $this->audit->record('clinic.expense_category_'.$event, 'expense_category', $category->id, $actor, clinicId: $category->clinic_id);
        $this->audit->recordChanges($log, $changes);
    }

    private function refuse(User $actor, Clinic $clinic, int $id, string $message): never
    {
        $this->audit->record('clinic.expense_category_write_refused', 'expense_category', $id, $actor, 'failure', clinicId: $clinic->id);

        throw ValidationException::withMessages(['code' => $message]);
    }
}
