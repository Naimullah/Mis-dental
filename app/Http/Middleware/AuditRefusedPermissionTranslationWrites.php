<?php

namespace App\Http\Middleware;

use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Permissions\PermissionTranslations;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AuditRefusedPermissionTranslationWrites
{
    public function handle(Request $request, Closure $next): Response
    {
        $actor = $request->user();
        $denied = $actor instanceof User && $actor->cannot(Permission::MANAGE_TRANSLATIONS);
        $response = $next($request);
        $permission = $request->route('permission');
        $locale = $request->route('locale');
        if ($denied && ($response->exception ?? null) instanceof AuthorizationException
            && $permission instanceof Permission && $locale instanceof Locale) {
            app(PermissionTranslations::class)->refused($actor, $permission, $locale, 'unauthorized');
        }

        return $response;
    }
}
