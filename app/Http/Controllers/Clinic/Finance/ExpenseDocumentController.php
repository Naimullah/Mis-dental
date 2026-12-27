<?php

namespace App\Http\Controllers\Clinic\Finance;

use App\Enums\ExpenseDocumentType;
use App\Http\Controllers\Controller;
use App\Http\Requests\ExpenseDocumentRequest;
use App\Models\Clinics\Clinic;
use App\Policies\ExpenseDocumentPolicy;
use App\Services\Finance\ExpenseDocuments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as FileResponse;
use Inertia\Inertia;
use Inertia\Response;

final class ExpenseDocumentController extends Controller
{
    public function __construct(private readonly ExpenseDocuments $documents, private readonly ExpenseDocumentPolicy $policy) {}

    public function index(Request $request, Clinic $clinic, int $expense): Response
    {
        $access = $this->policy->access($request->user(), $clinic);
        $parent = $this->policy->parentExpense($clinic, $expense, $access['view']);
        $q = $request->query('q');
        $type = $request->query('type');
        $filters = [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'type' => is_string($type) && ExpenseDocumentType::tryFrom($type) ? $type : '',
            'state' => $request->query('state') === 'archived' ? 'archived' : 'active',
            'sort' => $request->query('sort') === 'document_type' ? 'document_type' : 'created_at',
            'dir' => $request->query('dir') === 'asc' ? 'asc' : 'desc',
        ];
        $query = $this->documents->scoped($parent)
            ->join('users', 'users.id', '=', 'expense_documents.uploaded_by')
            ->select(['expense_documents.id', 'expense_documents.document_type', 'expense_documents.created_at', 'users.name as uploader']);
        if ($filters['state'] === 'archived') {
            $query->onlyTrashed();
        }
        if ($filters['type'] !== '') {
            $query->where('expense_documents.document_type', $filters['type']);
        }
        if ($filters['q'] !== '') {
            $text = mb_strtolower($filters['q']);
            $term = '%'.strtr($text, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $types = [];
            foreach (ExpenseDocumentType::cases() as $case) {
                $label = $case === ExpenseDocumentType::Contract ? __('Contract document') : __($case->name);
                if (str_contains(mb_strtolower($label), $text) || str_contains($case->value, $text)) {
                    $types[] = $case->value;
                }
            }
            $query->where(fn ($scope) => $scope->whereIn('expense_documents.document_type', $types)
                ->orWhereRaw("lower(users.name) LIKE ? ESCAPE '!'", [$term]));
        }
        $rows = $query->orderBy('expense_documents.'.$filters['sort'], $filters['dir'])->orderBy('expense_documents.id', $filters['dir'])
            ->paginate(20)->appends($filters);

        return Inertia::render('clinic/expenses/documents', [
            'clinic' => $clinic->only(['id', 'name']),
            'expense' => $parent->only(['id', 'expense_no', 'title']),
            'documents' => $rows,
            'filters' => $filters,
            'canCreate' => in_array($parent->branch_id, $access['create'], true),
            'canUpdate' => in_array($parent->branch_id, $access['update'], true),
        ]);
    }

    public function store(ExpenseDocumentRequest $request, Clinic $clinic, int $expense): RedirectResponse
    {
        $this->documents->upload($request->user(), $clinic, $expense, ExpenseDocumentType::from($request->validated('document_type')), $request->validated('file'));

        return to_route('clinic.expenses.documents.index', [$clinic, $expense]);
    }

    public function update(ExpenseDocumentRequest $request, Clinic $clinic, int $expense, int $document): RedirectResponse
    {
        $this->documents->changeType($request->user(), $clinic, $expense, $document, ExpenseDocumentType::from($request->validated('document_type')));

        return back();
    }

    public function archive(ExpenseDocumentRequest $request, Clinic $clinic, int $expense, int $document): RedirectResponse
    {
        $this->documents->archive($request->user(), $clinic, $expense, $document);

        return back();
    }

    public function restore(ExpenseDocumentRequest $request, Clinic $clinic, int $expense, int $document): RedirectResponse
    {
        $this->documents->restore($request->user(), $clinic, $expense, $document);

        return back();
    }

    public function download(Request $request, Clinic $clinic, int $expense, int $document): FileResponse
    {
        return $this->documents->download($request->user(), $clinic, $expense, $document);
    }
}
