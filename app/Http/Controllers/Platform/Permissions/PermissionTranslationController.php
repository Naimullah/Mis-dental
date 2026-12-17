<?php

namespace App\Http\Controllers\Platform\Permissions;

use App\Http\Controllers\Controller;
use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Permissions\PermissionTranslations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PermissionTranslationController extends Controller
{
    public function update(Request $request, Permission $permission, Locale $locale, PermissionTranslations $translations): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $translations->save($permission, $locale, $request->all(), $actor);

        return $this->done(__('Translations for :name saved.', ['name' => $permission->code]));
    }

    public function destroy(Request $request, Permission $permission, Locale $locale, PermissionTranslations $translations): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $translations->remove($permission, $locale, $actor);

        return $this->done(__('Translation removed.'));
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
