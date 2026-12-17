<?php

namespace App\Http\Controllers\Clinic\ConsentTemplates;

use App\Http\Controllers\Controller;
use App\Http\Requests\ConsentTemplates\ConsentTemplateVersionRequest;
use App\Http\Requests\ConsentTemplates\EndConsentTemplateVersionRequest;
use App\Models\ConsentTemplates\ConsentTemplate;
use App\Models\ConsentTemplates\ConsentTemplateVersion;
use App\Services\ConsentTemplates\ConsentTemplateVersionService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class ConsentTemplateVersionController extends Controller
{
    public function __construct(private readonly ConsentTemplateVersionService $versions) {}

    /** Lists versions without wording or storage key: only the hash, dates and a derived status. */
    public function index(Request $request, int $clinic, int $template): JsonResponse|Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:40'],
            'locale' => ['nullable', 'string', 'max:20'],
            'sort' => [Rule::in(['version_code', 'locale_code', 'effective_from', 'effective_to'])],
            'dir' => [Rule::in(['asc', 'desc'])],
            'per_page' => ['integer', Rule::in([10, 25, 50, 100])],
            'page' => ['integer', 'min:1'],
        ]);
        $query = $this->versions->visible($request->user(), $clinic, $template);
        if (($filters['locale'] ?? '') !== '') {
            $query->where('locale_code', $filters['locale']);
        }
        $term = trim($filters['q'] ?? '');
        if ($term !== '') {
            $query->whereRaw("version_code LIKE ? ESCAPE '!'", ['%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%']);
        }
        $page = $query->orderBy($filters['sort'] ?? 'effective_from', $filters['dir'] ?? 'desc')->orderBy('id')
            ->paginate($filters['per_page'] ?? 25, ['id', 'template_id', 'locale_code', 'version_code', 'text_hash', 'effective_from', 'effective_to', 'created_at'])
            ->appends($filters);
        $today = CarbonImmutable::now('UTC')->format('Y-m-d');
        $page->through(fn (ConsentTemplateVersion $row): array => [
            'id' => $row->getKey(), 'locale_code' => $row->locale_code, 'version_code' => $row->version_code,
            'text_hash' => $row->text_hash,
            'effective_from' => $row->effective_from->format('Y-m-d'), 'effective_to' => $row->effective_to?->format('Y-m-d'),
            'status' => $this->status($row, $today),
        ]);

        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($page)->header('Cache-Control', 'private, no-store');
        }

        $row = ConsentTemplate::forClinic($clinic)->withTrashed()->findOrFail($template, ['id', 'consent_code', 'consent_type', 'deleted_at']);
        $actor = $request->user();

        return Inertia::render('clinic/consent-templates/versions', [
            'template' => ['id' => $row->getKey(), 'consent_code' => $row->consent_code, 'consent_type' => $row->consent_type, 'archived' => $row->trashed()],
            'versions' => $page,
            'filters' => $filters,
            'locales' => DB::table('locales')->where('is_active', 1)->orderBy('code')->get(['code', 'english_name', 'native_name', 'text_direction']),
            'base' => route('clinic.consent-templates.versions.index', [$clinic, $template], false),
            'backUrl' => route('clinic.consent-templates.index', [$clinic], false),
            'today' => $today,
            'abilities' => [
                'create' => ! $row->trashed() && Gate::forUser($actor)->allows('create', [ConsentTemplateVersion::class, $clinic]),
                'update' => Gate::forUser($actor)->allows('update', [ConsentTemplateVersion::class, $clinic]),
            ],
        ]);
    }

    public function store(ConsentTemplateVersionRequest $request, int $clinic, int $template): RedirectResponse
    {
        $this->versions->create($request->user(), $clinic, $template, $request->validated());

        return back(303);
    }

    public function end(EndConsentTemplateVersionRequest $request, int $clinic, int $template, int $version): RedirectResponse
    {
        $this->versions->end($request->user(), $clinic, $template, $version, $request->validated('effective_to'));

        return back(303);
    }

    /** scheduled, current, ended or withdrawn (an empty period that never applied). */
    private function status(ConsentTemplateVersion $row, string $today): string
    {
        $from = $row->effective_from->format('Y-m-d');
        $to = $row->effective_to?->format('Y-m-d');
        if ($to !== null && $to === $from) {
            return 'withdrawn';
        }

        return match (true) {
            $from > $today => 'scheduled',
            $to !== null && $to <= $today => 'ended',
            default => 'current',
        };
    }
}
