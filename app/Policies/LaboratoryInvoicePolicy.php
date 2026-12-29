<?php

namespace App\Policies;

use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Clinics\ClinicManagementAccess;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Clinic-wide bills. Every action also needs view; entering, approving and voiding are separate. */
final class LaboratoryInvoicePolicy
{
    private const PERMISSIONS = [
        'view' => Permission::VIEW_LABORATORY_INVOICES,
        'create' => Permission::CREATE_LABORATORY_INVOICES,
        'update' => Permission::UPDATE_LABORATORY_INVOICES,
        'approve' => Permission::APPROVE_LABORATORY_INVOICES,
        'void' => Permission::VOID_LABORATORY_INVOICES,
    ];

    public function __construct(private readonly ClinicManagementAccess $access) {}

    public function authorize(?User $actor, Clinic $clinic, string $action): void
    {
        abort_unless($actor && isset(self::PERMISSIONS[$action]), 403);
        $this->access->authorize($actor, $clinic, self::PERMISSIONS['view']);
        if ($action !== 'view') {
            $this->access->authorize($actor, $clinic, self::PERMISSIONS[$action]);
        }
    }

    public function allows(?User $actor, Clinic $clinic, string $action): bool
    {
        try {
            $this->authorize($actor, $clinic, $action);

            return true;
        } catch (HttpException) {
            return false;
        }
    }
}
