<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Enums\BranchStatus;
use App\Enums\TemplateDocumentType;
use App\Http\Controllers\Controller;
use App\Http\Requests\DocumentTemplateRequest;
use App\Models\Clinics\Clinic;
use App\Models\Documents\DocumentTemplate;
use App\Models\Users\User;
use App\Policies\DocumentTemplatePolicy;
use App\Services\Documents\DocumentTemplates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Table 118, clinic portal. There is no delete: a template is deactivated. */
class DocumentTemplateController extends Controller
{
    public function __construct(private readonly DocumentTemplates $templates, private readonly DocumentTemplatePolicy $policy) {}

    public function index(Request $request, Clinic $clinic): Response
    {
        /** @var User $user */
        $user = $request->user();
        $this->policy->authorize($user, $clinic, 'view');

        $text = fn (string $key): string => is_string($request->query($key)) ? trim($request->query($key)) : '';
        $sort = $text('sort');
        $status = $text('status');
        $type = $text('type');
        $branch = $text('branch');
        $filters = [
            'q' => mb_substr($text('q'), 0, 100),
            'type' => TemplateDocumentType::tryFrom($type) !== null ? $type : '',
            'locale' => mb_substr($text('locale'), 0, 20),
            'branch' => $branch === 'clinic' || ctype_digit($branch) ? $branch : '',
            'status' => in_array($status, ['active', 'inactive'], true) ? $status : 'all',
            'sort' => in_array($sort, ['title', 'document_type', 'locale_code', 'version_no', 'is_active'], true) ? $sort : 'title',
            'dir' => $text('dir') === 'desc' ? 'desc' : 'asc',
        ];

        // Clinic-wide templates, and those of the branches the user may see.
        $visible = $this->policy->branchIds($user, $clinic, 'view');
        $query = DocumentTemplate::query()->where('clinic_id', $clinic->id)
            ->where(fn ($scope) => $scope->whereNull('branch_id')->orWhereIn('branch_id', $visible));
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(code) LIKE ? ESCAPE '!'", [$term]));
        }
        if ($filters['type'] !== '') {
            $query->where('document_type', $filters['type']);
        }
        if ($filters['locale'] !== '') {
            $query->where('locale_code', $filters['locale']);
        }
        if ($filters['branch'] === 'clinic') {
            $query->whereNull('branch_id');
        } elseif ($filters['branch'] !== '') {
            $query->where('branch_id', (int) $filters['branch']);
        }
        if ($filters['status'] !== 'all') {
            $query->where('is_active', $filters['status'] === 'active');
        }

        $editable = $this->policy->branchIds($user, $clinic, 'update');
        $abilities = $this->policy->abilities($user, $clinic);
        $creatable = $this->policy->branchIds($user, $clinic, 'create');

        return Inertia::render('clinic/document-templates/index', [
            'clinic' => $clinic->only(['id', 'name', 'default_locale_code']),
            'filters' => $filters,
            'abilities' => $abilities,
            'templates' => $query->orderBy($filters['sort'], $filters['dir'])->orderBy('id')->paginate(25)->withQueryString()
                ->through(fn (DocumentTemplate $row): array => [
                    ...$row->only(['id', 'code', 'branch_id', 'locale_code', 'title', 'paper_size', 'header_text', 'footer_text',
                        'show_logo', 'version_no', 'numbering_system_code', 'is_active']),
                    'document_type' => $row->document_type->value,
                    'can_update' => $abilities['update'] && ($row->branch_id === null || in_array($row->branch_id, $editable, true)),
                ]),
            'branches' => DB::table('clinic_branches')->where('clinic_id', $clinic->id)->whereIn('id', $visible)->orderBy('name')
                ->get(['id', 'name', 'status'])->map(function (object $record) use ($creatable): array {
                    $branch = (array) $record;

                    return ['id' => (int) $branch['id'], 'name' => $branch['name'],
                        'can_create' => in_array((int) $branch['id'], $creatable, true) && $branch['status'] !== BranchStatus::Closed->value];
                }),
            'locales' => DB::table('clinic_supported_locales as c')->join('locales as l', 'l.code', '=', 'c.locale_code')
                ->where('c.clinic_id', $clinic->id)->where('c.is_enabled', true)->where('l.is_active', true)
                ->orderBy('l.code')->get(['l.code', 'l.english_name', 'l.native_name']),
            'types' => array_map(fn (TemplateDocumentType $case): array => ['value' => $case->value, 'label' => $case->label()], TemplateDocumentType::cases()),
            'paperSizes' => DocumentTemplate::PAPER_SIZES,
        ]);
    }

    public function store(DocumentTemplateRequest $request, Clinic $clinic): RedirectResponse
    {
        $this->templates->create($request->user(), $clinic, $request->validated());

        return back();
    }

    public function update(DocumentTemplateRequest $request, Clinic $clinic, int $template): RedirectResponse
    {
        $this->templates->update($request->user(), $clinic, $template, $request->validated());

        return back();
    }

    public function status(Request $request, Clinic $clinic, int $template): RedirectResponse
    {
        $active = (bool) $request->validate(['is_active' => ['required', 'boolean']])['is_active'];
        $this->templates->setActive($request->user(), $clinic, $template, $active);

        return back();
    }
}
