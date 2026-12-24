<?php

namespace App\Policies;

use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Clinics\ClinicManagementAccess;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class AccountingPeriodPolicy
{
    private const ACTIONS = [
        'view' => Permission::VIEW_ACCOUNTING_PERIODS,
        'create' => Permission::CREATE_ACCOUNTING_PERIODS,
        'update' => Permission::UPDATE_ACCOUNTING_PERIODS,
    ];

    public function __construct(private readonly ClinicManagementAccess $access) {}

    public function allows(?User $actor, Clinic $clinic, string $action): bool
    {
        if ($actor === null || ! isset(self::ACTIONS[$action])) {
            return false;
        }
        try {
            $this->access->authorize($actor, $clinic, self::ACTIONS['view']);
            $this->access->authorize($actor, $clinic, self::ACTIONS[$action]);
        } catch (HttpException) {
            return false;
        }

        return true;
    }

    public function authorize(?User $actor, Clinic $clinic, string $action): void
    {
        abort_unless($this->allows($actor, $clinic, $action), 403);
    }

    /** @return array{view: bool, create: bool, update: bool} */
    public function abilities(?User $actor, Clinic $clinic): array
    {
        return ['view' => $this->allows($actor, $clinic, 'view'), 'create' => $this->allows($actor, $clinic, 'create'), 'update' => $this->allows($actor, $clinic, 'update')];
    }
}
