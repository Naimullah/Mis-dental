<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Clinics\ClinicManagementAccess;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Table 118: clinic-scoped. An active clinic's administrator with the permission; a branch's template also needs
 * the permission in that branch. Default deny; every action also needs view.
 */
final class DocumentTemplatePolicy
{
    private const ACTIONS = [
        'view' => Permission::VIEW_DOCUMENT_TEMPLATES,
        'create' => Permission::CREATE_DOCUMENT_TEMPLATES,
        'update' => Permission::UPDATE_DOCUMENT_TEMPLATES,
    ];

    public function __construct(private readonly ClinicManagementAccess $clinics, private readonly BranchMembershipAccess $branches) {}

    public function allows(?User $actor, Clinic $clinic, string $action, ?int $branchId = null): bool
    {
        if ($actor === null || ! isset(self::ACTIONS[$action])) {
            return false;
        }

        try {
            $this->clinics->authorize($actor, $clinic, self::ACTIONS['view']);
            $this->clinics->authorize($actor, $clinic, self::ACTIONS[$action]);
        } catch (HttpException) {
            return false;
        }

        return $branchId === null || in_array($branchId, $this->branchIds($actor, $clinic, $action), true);
    }

    /**
     * The clinic's branches in which the user holds both view and the action.
     *
     * @return list<int>
     */
    public function branchIds(User $actor, Clinic $clinic, string $action): array
    {
        return array_values(ClinicBranch::query()->where('clinic_id', $clinic->id)->get()
            ->filter(function (ClinicBranch $branch) use ($actor, $action): bool {
                $held = $this->branches->permissions($actor, $branch);

                return in_array(self::ACTIONS['view'], $held, true) && in_array(self::ACTIONS[$action], $held, true);
            })
            ->pluck('id')->map(fn ($id): int => (int) $id)->all());
    }

    public function authorize(?User $actor, Clinic $clinic, string $action, ?int $branchId = null): void
    {
        abort_unless($this->allows($actor, $clinic, $action, $branchId), 403);
    }

    /** @return array{view: bool, create: bool, update: bool} */
    public function abilities(?User $actor, Clinic $clinic): array
    {
        return ['view' => $this->allows($actor, $clinic, 'view'), 'create' => $this->allows($actor, $clinic, 'create'), 'update' => $this->allows($actor, $clinic, 'update')];
    }
}
