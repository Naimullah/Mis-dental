<?php

namespace App\Http\Controllers\Platform\IdentityDocumentTypes;

use App\Http\Controllers\Controller;
use App\Http\Requests\IdentityDocumentTypeRequest;
use App\Http\Requests\IdentityDocumentTypeTranslationRequest;
use App\Models\Countries\Country;
use App\Models\IdentityDocumentTypes\IdentityDocumentType;
use App\Policies\IdentityDocumentTypePolicy;
use App\Services\IdentityDocumentTypes\IdentityDocumentTypeExporter;
use App\Services\IdentityDocumentTypes\IdentityDocumentTypeQuery;
use App\Services\IdentityDocumentTypes\IdentityDocumentTypeService;
use App\Services\IdentityDocumentTypes\IdentityDocumentTypeTranslationService;
use App\Support\SafeDocumentPattern;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** P01.08 identity document types. */
class IdentityDocumentTypeController extends Controller
{
    public function __construct(
        private readonly IdentityDocumentTypeService $types,
        private readonly IdentityDocumentTypeQuery $query,
        private readonly IdentityDocumentTypePolicy $policy,
        private readonly IdentityDocumentTypeTranslationService $translations,
    ) {}

    public function index(Request $request): Response
    {
        $this->policy->authorize($request->user(), 'view');
        $abilities = $this->policy->abilities($request->user());
        $filters = $this->query->filters($request);
        $hasCountry = $this->countryExists($filters['country']);

        $types = $hasCountry ? $this->query->build($filters)->paginate($filters['per_page'])->withQueryString() : null;
        $counts = $types === null ? [] : $this->types->documentCounts(array_values($types->getCollection()->pluck('id')->all()));
        $types = $types?->through(fn (IdentityDocumentType $type): array => [
            'id' => $type->id,
            'country_code' => $type->country_code,
            'code' => $type->code,
            'name' => $type->name,
            'optional_format_regex' => $type->optional_format_regex,
            'is_active' => $type->is_active,
            'documents_count' => $counts[$type->id] ?? null,
        ]);

        return Inertia::render('platform/master-data/identity-document-types/index', [
            'documentTypes' => $types,
            'translationData' => $types === null ? null : $this->translations->forPage(
                $filters['country'],
                array_values($types->getCollection()->pluck('id')->all()),
                app()->getLocale(),
            ),
            'filters' => $filters,
            'countries' => Country::query()->orderBy('english_name')->get(['iso2', 'english_name', 'is_active'])
                ->map(fn (Country $country): array => ['iso2' => $country->iso2, 'english_name' => $country->english_name, 'is_active' => $country->is_active]),
            'patternMaxLength' => SafeDocumentPattern::MAX_LENGTH,
            'abilities' => $abilities,
            'exportsAvailable' => IdentityDocumentTypeExporter::available(),
        ]);
    }

    public function store(IdentityDocumentTypeRequest $request): RedirectResponse
    {
        $type = $this->types->create($request->validated());

        return $this->done(__('Document type :code created.', ['code' => $type->code]));
    }

    public function update(IdentityDocumentTypeRequest $request, IdentityDocumentType $documentType): RedirectResponse
    {
        $this->types->update($documentType->id, $request->validated());

        return $this->done(__('Document type :code updated.', ['code' => $documentType->code]));
    }

    public function updateStatus(Request $request, IdentityDocumentType $documentType): RedirectResponse
    {
        $this->policy->authorize($request->user(), 'update');
        $validated = $request->validate(['is_active' => ['required', 'boolean']]);
        $active = filter_var($validated['is_active'], FILTER_VALIDATE_BOOLEAN);

        $active ? $this->types->activate($documentType->id) : $this->types->deactivate($documentType->id);

        return $this->done($active
            ? __('Document type :code activated.', ['code' => $documentType->code])
            : __('Document type :code deactivated.', ['code' => $documentType->code]));
    }

    public function updateTranslations(IdentityDocumentTypeTranslationRequest $request, IdentityDocumentType $documentType): RedirectResponse
    {
        $this->policy->authorize($request->user(), 'view');
        $this->translations->sync($documentType, $request->validated('translations'));

        return $this->done(__('Translations for :name saved.', ['name' => $documentType->name]));
    }

    public function exportXlsx(Request $request, IdentityDocumentTypeExporter $exporter): HttpResponse
    {
        return $exporter->xlsx($this->exportQuery($request));
    }

    public function exportPdf(Request $request, IdentityDocumentTypeExporter $exporter): HttpResponse
    {
        return $exporter->pdf($this->exportQuery($request));
    }

    /** @return Builder<IdentityDocumentType> */
    private function exportQuery(Request $request): Builder
    {
        $this->policy->authorize($request->user(), 'view');
        $filters = $this->query->filters($request);
        abort_unless($this->countryExists($filters['country']), 422, __('Choose a country first.'));

        return $this->query->build($filters);
    }

    private function countryExists(string $code): bool
    {
        return $code !== '' && Country::query()->whereKey($code)->exists();
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
