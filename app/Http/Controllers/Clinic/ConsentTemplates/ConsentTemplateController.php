<?php

namespace App\Http\Controllers\Clinic\ConsentTemplates;

use App\Http\Controllers\Controller;
use App\Http\Requests\ConsentTemplates\ConsentTemplateRequest;
use App\Models\ConsentTemplates\ConsentTemplate;
use App\Models\ConsentTemplates\ConsentTemplateVersion;
use App\Services\ConsentTemplates\ConsentTemplateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class ConsentTemplateController extends Controller
{
    public function index(Request $request, int $clinic): JsonResponse|Response
    {
        Gate::authorize('viewAny', [ConsentTemplate::class, $clinic]);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:40'],
            'status' => [Rule::in(['all', 'active', 'inactive', 'archived'])],
            'sort' => [Rule::in(['consent_code', 'consent_type'])],
            'dir' => [Rule::in(['asc', 'desc'])],
            'per_page' => ['integer', Rule::in([10, 25, 50, 100])],
            'page' => ['integer', 'min:1'],
        ]);
        $query = ConsentTemplate::forClinic($clinic);
        $status = $filters['status'] ?? 'all';
        if ($status === 'archived') {
            $query->onlyTrashed();
        } elseif ($status !== 'all') {
            $query->where('is_active', $status === 'active');
        }
        $term = trim($filters['q'] ?? '');
        if ($term !== '') {
            $like = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(consent_code LIKE ? ESCAPE '!' OR consent_type LIKE ? ESCAPE '!')", [$like, $like]);
        }

        $templates = $query->orderBy($filters['sort'] ?? 'consent_code', $filters['dir'] ?? 'asc')
            ->orderBy('id')->paginate($filters['per_page'] ?? 25, ['id', 'consent_code', 'consent_type', 'is_active'])
            ->appends($filters);

        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($templates);
        }

        $abilities = [];
        foreach (['create', 'update', 'delete', 'restore'] as $ability) {
            $abilities[$ability] = Gate::allows($ability, [ConsentTemplate::class, $clinic]);
        }
        $abilities['versions'] = Gate::allows('viewAny', [ConsentTemplateVersion::class, $clinic]);

        return Inertia::render('clinic/consent-templates/index', [
            'templates' => $templates,
            'base' => route('clinic.consent-templates.index', ['clinic' => $clinic], false),
            'filters' => $filters,
            'abilities' => $abilities,
            'protectedCodes' => config('consent-templates.protected_codes'),
        ]);
    }

    public function store(ConsentTemplateRequest $request, int $clinic, ConsentTemplateService $service): RedirectResponse
    {
        $service->save($request->user(), $clinic, null, $request->validated());

        return back(303);
    }

    public function update(ConsentTemplateRequest $request, int $clinic, int $template, ConsentTemplateService $service): RedirectResponse
    {
        $service->save($request->user(), $clinic, $template, $request->validated());

        return back(303);
    }

    public function destroy(Request $request, int $clinic, int $template, ConsentTemplateService $service): RedirectResponse
    {
        $service->archive($request->user(), $clinic, $template);

        return back(303);
    }

    public function restore(Request $request, int $clinic, int $template, ConsentTemplateService $service): RedirectResponse
    {
        $service->restore($request->user(), $clinic, $template);

        return back(303);
    }
}
