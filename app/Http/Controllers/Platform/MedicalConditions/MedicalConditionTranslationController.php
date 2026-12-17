<?php

namespace App\Http\Controllers\Platform\MedicalConditions;

use App\Http\Controllers\Controller;
use App\Http\Requests\MedicalConditions\MedicalConditionTranslationRequest;
use App\Services\MedicalConditions\MedicalConditionTranslations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class MedicalConditionTranslationController extends Controller
{
    public function index(Request $request, int $condition, MedicalConditionTranslations $translations): JsonResponse
    {
        return response()->json(['data' => $translations->forCondition($request->user(), $condition)]);
    }

    public function upsert(MedicalConditionTranslationRequest $request, int $condition, string $locale, MedicalConditionTranslations $translations): RedirectResponse
    {
        $translations->save($request->user(), $condition, $locale, $request->validated());

        return back(303);
    }
}
