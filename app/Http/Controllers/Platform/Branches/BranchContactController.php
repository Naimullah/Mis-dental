<?php

namespace App\Http\Controllers\Platform\Branches;

use App\Enums\BranchStatus;
use App\Enums\ClinicContactType;
use App\Enums\ClinicStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveBranchContactRequest;
use App\Models\Branches\BranchContact;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Services\Clinics\ClinicContactQuery;
use App\Services\Clinics\ClinicContactService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class BranchContactController extends Controller
{
    public function __construct(private readonly ClinicContactService $contacts) {}

    public function index(Request $request, Clinic $clinic, ClinicBranch $branch, ClinicContactQuery $query): Response
    {
        $filters = $query->filters($request);
        $filters['clinic'] = '';

        return Inertia::render('platform/tenants/clinic-contacts/index', [
            'contacts' => $query->paginate($filters, $branch),
            'filters' => $filters,
            'clinics' => [$clinic->only(['id', 'name', 'status'])],
            'branch' => $branch->only(['id', 'name']),
            'branchContactsUrl' => route('platform.tenants.clinics.branches.contacts.index', [$clinic, $branch], false),
            'types' => array_map(fn (ClinicContactType $type): array => ['value' => $type->value, 'label' => $type->label()], ClinicContactType::cases()),
            'canManage' => $clinic->status !== ClinicStatus::Closed && $branch->status !== BranchStatus::Closed
                && $request->user()->can(Permission::MANAGE_BRANCH_CONTACTS),
        ]);
    }

    public function store(SaveBranchContactRequest $request, Clinic $clinic, ClinicBranch $branch): RedirectResponse
    {
        $this->contacts->save($request->user(), $clinic, null, $request->validated(), $branch);

        return back();
    }

    public function update(SaveBranchContactRequest $request, Clinic $clinic, ClinicBranch $branch, BranchContact $contact): RedirectResponse
    {
        $this->contacts->save($request->user(), $clinic, $contact->id, $request->validated(), $branch);

        return back();
    }

    public function destroy(Request $request, Clinic $clinic, ClinicBranch $branch, BranchContact $contact): RedirectResponse
    {
        $this->contacts->remove($request->user(), $clinic, $contact->id, $branch);

        return back();
    }
}
