<?php

namespace App\Http\Controllers\Clinic\DocumentNumberingPolicies;

use App\Enums\DocumentType;
use App\Enums\NumberResetPeriod;
use App\Http\Controllers\Controller;
use App\Http\Requests\DocumentNumberingPolicies\DocumentNumberingPolicyRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\DocumentNumberingPolicies\DocumentNumberingPolicy;
use App\Models\Permissions\Permission;
use App\Services\Access\BranchMembershipAccess;
use App\Services\DocumentNumberingPolicies\DocumentNumberingPolicyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class DocumentNumberingPolicyController extends Controller
{
    public function __construct(
        private readonly DocumentNumberingPolicyService $policies,
        private readonly BranchMembershipAccess $access,
    ) {}

    /** JSON for API calls; the Inertia page for the browser. Search matches the prefix or the document type. */
    public function index(Request $request, string $clinic, ClinicBranch $branch): JsonResponse|Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'document_type' => ['nullable', Rule::in(DocumentType::values())],
            'scope' => [Rule::in(['all', 'clinic', 'branch'])],
            'status' => [Rule::in(['all', 'active', 'inactive', 'archived'])],
            'sort' => [Rule::in(['document_type', 'prefix', 'scope', 'status', 'updated_at'])],
            'dir' => [Rule::in(['asc', 'desc'])],
            'per_page' => ['integer', Rule::in([10, 25, 50, 100])],
            'page' => ['integer', 'min:1'],
        ]);
        $query = $this->policies->visible($request->user(), $branch);
        $status = $filters['status'] ?? 'all';
        if ($status === 'archived') {
            $query->onlyTrashed();
        } elseif ($status !== 'all') {
            $query->where('document_numbering_policies.is_active', $status === 'active' ? 1 : 0);
        }
        if (($filters['document_type'] ?? null) !== null) {
            $query->where('document_numbering_policies.document_type', $filters['document_type']);
        }
        match ($filters['scope'] ?? 'all') {
            'clinic' => $query->whereNull('document_numbering_policies.branch_id'),
            'branch' => $query->whereNotNull('document_numbering_policies.branch_id'),
            default => null,
        };
        $term = trim($filters['q'] ?? '');
        if ($term !== '') {
            $like = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(document_numbering_policies.prefix LIKE ? ESCAPE '!' OR document_numbering_policies.document_type LIKE ? ESCAPE '!')", [$like, $like]);
        }
        $sort = $filters['sort'] ?? 'document_type';
        $direction = $filters['dir'] ?? 'asc';
        if ($sort === 'scope') {
            $query->orderByRaw('document_numbering_policies.branch_id IS NULL '.($direction === 'asc' ? 'DESC' : 'ASC'));
        } else {
            $query->orderBy('document_numbering_policies.'.match ($sort) {
                'status' => 'is_active', default => $sort
            }, $direction);
        }

        $page = $query->orderBy('document_numbering_policies.id')
            ->paginate($filters['per_page'] ?? 25, [
                'document_numbering_policies.id', 'document_numbering_policies.branch_id', 'document_numbering_policies.document_type',
                'document_numbering_policies.prefix', 'document_numbering_policies.include_year', 'document_numbering_policies.number_width',
                'document_numbering_policies.reset_period', 'document_numbering_policies.is_active', 'document_numbering_policies.deleted_at',
                'document_numbering_policies.updated_at',
            ])->appends($filters);
        $page->getCollection()->transform(function (DocumentNumberingPolicy $policy): DocumentNumberingPolicy {
            $policy->setAttribute('scope', $policy->branch_id === null ? 'clinic' : 'branch');
            $policy->setAttribute('example', $policy->format(1, (int) now()->year));

            return $policy;
        });

        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($page)->header('Cache-Control', 'private, no-store');
        }

        $granted = $this->access->permissions($request->user(), $branch);
        $can = fn (string $code): bool => in_array($code, $granted, true);
        $wide = fn (string $code): bool => $can($code) && $this->policies->clinicWideAllowed($request->user(), $branch, $code);

        return Inertia::render('clinic/document-numbering-policies/index', [
            'branch' => ['id' => $branch->getKey(), 'name' => $branch->name],
            'policies' => $page,
            'filters' => $filters,
            'types' => DocumentType::values(),
            'resetPeriods' => NumberResetPeriod::values(),
            'base' => route('clinic.document_numbering_policies.index', [$branch->clinic_id, $branch->getKey()], false),
            'abilities' => [
                'create' => $can(Permission::CREATE_DOCUMENT_NUMBERING_POLICIES),
                'update' => $can(Permission::UPDATE_DOCUMENT_NUMBERING_POLICIES),
                'archive' => $can(Permission::ARCHIVE_DOCUMENT_NUMBERING_POLICIES),
                'restore' => $can(Permission::RESTORE_DOCUMENT_NUMBERING_POLICIES),
            ],
            'clinicWide' => [
                'create' => $wide(Permission::CREATE_DOCUMENT_NUMBERING_POLICIES),
                'update' => $wide(Permission::UPDATE_DOCUMENT_NUMBERING_POLICIES),
                'archive' => $wide(Permission::ARCHIVE_DOCUMENT_NUMBERING_POLICIES),
                'restore' => $wide(Permission::RESTORE_DOCUMENT_NUMBERING_POLICIES),
            ],
        ]);
    }

    public function store(DocumentNumberingPolicyRequest $request, string $clinic, ClinicBranch $branch): RedirectResponse
    {
        $this->policies->create($request->user(), $branch, $request->validated());

        return back(303);
    }

    public function update(DocumentNumberingPolicyRequest $request, string $clinic, ClinicBranch $branch, int $policy): RedirectResponse
    {
        $this->policies->update($request->user(), $branch, $policy, $request->validated());

        return back(303);
    }

    public function activate(Request $request, string $clinic, ClinicBranch $branch, int $policy): RedirectResponse
    {
        $this->policies->activate($request->user(), $branch, $policy);

        return back(303);
    }

    public function deactivate(Request $request, string $clinic, ClinicBranch $branch, int $policy): RedirectResponse
    {
        $this->policies->deactivate($request->user(), $branch, $policy);

        return back(303);
    }

    public function archive(Request $request, string $clinic, ClinicBranch $branch, int $policy): RedirectResponse
    {
        $this->policies->archive($request->user(), $branch, $policy);

        return back(303);
    }

    public function restore(Request $request, string $clinic, ClinicBranch $branch, int $policy): RedirectResponse
    {
        $this->policies->restore($request->user(), $branch, $policy);

        return back(303);
    }
}
