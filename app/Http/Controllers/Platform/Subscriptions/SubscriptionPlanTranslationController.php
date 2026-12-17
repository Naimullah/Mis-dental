<?php

namespace App\Http\Controllers\Platform\Subscriptions;

use App\Enums\SubscriptionPlanStatus;
use App\Http\Controllers\Controller;
use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Services\SubscriptionPlanTranslations;
use App\Support\SafeText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

/** P04.07 translations of one subscription plan. */
class SubscriptionPlanTranslationController extends Controller
{
    public function index(Request $request, SubscriptionPlan $plan, SubscriptionPlanTranslations $translations): Response
    {
        $filters = $translations->filters($request);
        $retired = $plan->status === SubscriptionPlanStatus::Retired;

        return Inertia::render('platform/subscription-plans/translations', [
            'plan' => $plan->only(['id', 'code', 'name']),
            'filters' => $filters,
            'translations' => $translations->paginate($plan, $filters),
            'locales' => Locale::query()->orderBy('code')->get(['code', 'english_name', 'text_direction', 'is_active']),
            'canManage' => ! $retired && $request->user()->can(Permission::MANAGE_SUBSCRIPTION_PLAN_TRANSLATIONS),
            'isRetired' => $retired,
        ]);
    }

    public function update(Request $request, SubscriptionPlan $plan, Locale $locale, SubscriptionPlanTranslations $translations): RedirectResponse
    {
        $input = $request->all();
        foreach (['display_name', 'public_description'] as $field) {
            if (is_string($input[$field] ?? null)) {
                $input[$field] = SafeText::normalize($input[$field]);
            }
        }
        if (($input['public_description'] ?? null) === '') {
            $input['public_description'] = null;
        }

        $data = Validator::make($input, [
            'display_name' => ['bail', 'required', 'string', 'max:180', SafeText::rule()],
            'public_description' => ['bail', 'nullable', 'string', 'max:4000', SafeText::rule()],
            'plan_id' => ['missing'],
            'locale_code' => ['missing'],
        ])->validate();
        $translations->save($request->user(), $plan, $locale, $data);

        return back();
    }

    public function destroy(Request $request, SubscriptionPlan $plan, Locale $locale, SubscriptionPlanTranslations $translations): RedirectResponse
    {
        $translations->remove($request->user(), $plan, $locale);

        return back();
    }
}
