<?php

namespace App\Policies;

use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Clinics\ClinicManagementAccess;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Clinic administrators only. A payment amount is a net salary, so changing anything also needs
 * the payroll view_sensitive permission, and without it no amount is shown. Default is deny.
 */
final class PayrollPaymentPolicy
{
    public const ACTIONS = [
        'view' => Permission::VIEW_PAYROLL_PAYMENTS,
        'create' => Permission::CREATE_PAYROLL_PAYMENTS,
        'update' => Permission::UPDATE_PAYROLL_PAYMENTS,
        'post' => Permission::POST_PAYROLL_PAYMENTS,
        'reverse' => Permission::REVERSE_PAYROLL_PAYMENTS,
    ];

    public function __construct(private readonly ClinicManagementAccess $access) {}

    public function allows(?User $actor, Clinic $clinic, string $action): bool
    {
        if ($actor === null || ! isset(self::ACTIONS[$action])) {
            return false;
        }
        $needed = [self::ACTIONS['view'], self::ACTIONS[$action]];
        if ($action !== 'view') {
            $needed[] = Permission::VIEW_SENSITIVE_PAYROLLS;
        }

        return $this->holds($actor, $clinic, array_unique($needed));
    }

    public function sensitive(?User $actor, Clinic $clinic): bool
    {
        return $actor !== null && $this->holds($actor, $clinic, [self::ACTIONS['view'], Permission::VIEW_SENSITIVE_PAYROLLS]);
    }

    public function authorize(?User $actor, Clinic $clinic, string $action): void
    {
        abort_unless($this->allows($actor, $clinic, $action), 403);
    }

    /** @return array<string, bool> */
    public function abilities(?User $actor, Clinic $clinic): array
    {
        $abilities = ['view_sensitive' => $this->sensitive($actor, $clinic)];
        foreach (array_keys(self::ACTIONS) as $action) {
            $abilities[$action] = $this->allows($actor, $clinic, $action);
        }

        return $abilities;
    }

    /** @param array<int, string> $codes */
    private function holds(User $actor, Clinic $clinic, array $codes): bool
    {
        try {
            foreach ($codes as $code) {
                $this->access->authorize($actor, $clinic, $code);
            }
        } catch (HttpException) {
            return false;
        }

        return true;
    }
}
