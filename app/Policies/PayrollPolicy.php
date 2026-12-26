<?php

namespace App\Policies;

use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Clinics\ClinicManagementAccess;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Without view_sensitive a user sees no amounts and can change nothing. */
final class PayrollPolicy
{
    public const ACTIONS = [
        'view' => Permission::VIEW_PAYROLLS,
        'view_sensitive' => Permission::VIEW_SENSITIVE_PAYROLLS,
        'create' => Permission::CREATE_PAYROLLS,
        'update' => Permission::UPDATE_PAYROLLS,
        'approve' => Permission::APPROVE_PAYROLLS,
        'pay' => Permission::PAY_PAYROLLS,
        'reverse' => Permission::REVERSE_PAYROLLS,
    ];

    public function __construct(private readonly ClinicManagementAccess $access) {}

    public function allows(?User $actor, Clinic $clinic, string $action): bool
    {
        if ($actor === null || ! isset(self::ACTIONS[$action])) {
            return false;
        }
        $needed = ['view', $action];
        if ($action !== 'view') {
            $needed[] = 'view_sensitive';
        }
        try {
            foreach (array_unique($needed) as $key) {
                $this->access->authorize($actor, $clinic, self::ACTIONS[$key]);
            }
        } catch (HttpException) {
            return false;
        }

        return true;
    }

    public function authorize(?User $actor, Clinic $clinic, string $action): void
    {
        abort_unless($this->allows($actor, $clinic, $action), 403);
    }

    /** @return array<string, bool> */
    public function abilities(?User $actor, Clinic $clinic): array
    {
        $abilities = [];
        foreach (array_keys(self::ACTIONS) as $action) {
            $abilities[$action] = $this->allows($actor, $clinic, $action);
        }

        return $abilities;
    }
}
