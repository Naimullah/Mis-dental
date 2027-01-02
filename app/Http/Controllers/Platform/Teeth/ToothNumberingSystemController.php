<?php

namespace App\Http\Controllers\Platform\Teeth;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveToothTranslationRequest;
use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Models\Teeth\ToothNumberingSystem;
use App\Models\Users\User;
use App\Services\Teeth\DentalCatalogTranslations;
use App\Services\Teeth\ToothNumbering;
use App\Services\Teeth\ToothNumberingSystemService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** S03.03 tooth numbering systems (platform master data). */
class ToothNumberingSystemController extends Controller
{
    public function __construct(private readonly ToothNumberingSystemService $systems) {}

    public function index(Request $request, ToothNumbering $numbering): Response
    {
        $complete = $numbering->completeSystemCodes();
        $canTranslate = $request->user()->can(Permission::MANAGE_TOOTH_NUMBERING_TRANSLATIONS);
        $canMap = $request->user()->can(Permission::CREATE_TOOTH_MAPPINGS);
        $systems = ToothNumberingSystem::query()->orderBy('code')->withLocalizedName(app()->getLocale());
        if ($canTranslate) {
            $systems->with('translations:numbering_system_code,locale_code,display_name');
        }

        $teeth = $canMap ? \Illuminate\Support\Facades\DB::table('teeth')->orderBy('tooth_code')->get(['id','tooth_code','tooth_name']) : collect();
        $mapped = $canMap ? \Illuminate\Support\Facades\DB::table('tooth_number_mappings')->get(['tooth_id','numbering_system_code'])->groupBy('numbering_system_code') : collect();

        return Inertia::render('platform/master-data/tooth-numbering-systems/index', [
            'canMap' => $canMap,
            'systems' => $systems->get()
                ->map(fn (ToothNumberingSystem $system): array => [
                    'code' => $system->code,
                    'name' => $system->name,
                    'localized_name' => $system->localized_name,
                    'is_active' => $system->is_active,
                    'is_default' => $system->code === ToothNumbering::DEFAULT,
                    'missing' => $teeth->whereNotIn('id', $mapped->get($system->code, collect())->pluck('tooth_id'))->values(),
                    'has_mapping' => in_array($system->code, $complete, true),
                    ...($canTranslate ? ['translations' => $system->translations] : []),
                ])->values(),
            'canManage' => $request->user()?->can(Permission::MANAGE_TOOTH_NUMBERING) ?? false,
            'canTranslate' => $canTranslate,
            'translationLocales' => $canTranslate
                ? Locale::query()->orderBy('english_name')->get(['code', 'english_name', 'native_name', 'is_active'])
                : [],
        ]);
    }

    public function saveTranslation(SaveToothTranslationRequest $request, ToothNumberingSystem $system, Locale $locale, DentalCatalogTranslations $translations): RedirectResponse
    {
        $translations->save($system, $locale, $request->validated('display_name'), $this->actor($request), $request->has('expected_name') ? (string) $request->input('expected_name') : null);

        return back();
    }

    public function removeTranslation(Request $request, ToothNumberingSystem $system, Locale $locale, DentalCatalogTranslations $translations): RedirectResponse
    {
        $translations->remove($system, $locale, $this->actor($request));

        return back();
    }

    public function update(Request $request, string $code): RedirectResponse
    {
        $this->systems->rename($this->actor($request), $code, $request->input('name'));

        return $this->done(__('Tooth numbering system :code updated.', ['code' => $code]));
    }

    public function updateStatus(Request $request, string $code): RedirectResponse
    {
        $system = $this->systems->setActive($this->actor($request), $code, $request->input('is_active'));

        return $this->done($system->is_active
            ? __('Tooth numbering system :code turned on.', ['code' => $code])
            : __('Tooth numbering system :code turned off.', ['code' => $code]));
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
