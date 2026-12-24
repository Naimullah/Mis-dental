<?php

namespace App\Http\Middleware;

use App\Services\Audit\MasterDataAudit;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * P02: a signed-in user's refused attempt to save reference translations (403) is recorded.
 * Runs outside the route's own middleware, so it sees the refusal after the fact and keeps the
 * record regardless of the refused request.
 */
class AuditRefusedTranslationWrites
{
    private const ENTITIES = [
        'platform.master-data.countries.translations.update' => 'country_translation',
        'platform.master-data.currencies.translations.update' => 'currency_translation',
        'platform.master-data.license-types.translations.update' => 'license_type_translation',
        'platform.master-data.identity-document-types.translations.update' => 'identity_document_type_translation',
        'platform.master-data.tax-codes.translations.update' => 'tax_code_translation',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $entity = self::ENTITIES[$request->route()?->getName() ?? ''] ?? null;
        $embedded = $request->has('translations') && $request->routeIs(
            'platform.master-data.identity-document-types.store', 'platform.master-data.identity-document-types.update',
        );
        if ($embedded) {
            $entity = 'identity_document_type_translation';
        }
        if ($entity !== null && $response->getStatusCode() === 403 && $request->user() !== null) {
            $parent = array_values($request->route()->parameters())[0] ?? ($embedded ? 'new' : null);
            $id = $parent instanceof Model ? $parent->getKey() : $parent;
            if (is_scalar($id) && (string) $id !== '') {
                app(MasterDataAudit::class)->refused($entity, (string) $id);
            }
        }

        return $response;
    }
}
