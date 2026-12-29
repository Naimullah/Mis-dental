<?php

namespace App\Policies;

use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Clinics\ClinicManagementAccess;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Bill lines are clinic-wide, like the bills. Every action needs bill view and line view; update covers removal. */
final class LaboratoryInvoiceItemPolicy
{
    private const PERMISSIONS = [
        'view' => Permission::VIEW_LABORATORY_INVOICE_ITEMS,
        'create' => Permission::CREATE_LABORATORY_INVOICE_ITEMS,
        'update' => Permission::UPDATE_LABORATORY_INVOICE_ITEMS,
    ];

    public function __construct(private readonly ClinicManagementAccess $access) {}

    public function authorize(?User $actor, Clinic $clinic, string $action): void
    {
        abort_unless($actor && isset(self::PERMISSIONS[$action]), 403);
        $this->access->authorize($actor, $clinic, Permission::VIEW_LABORATORY_INVOICES);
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
