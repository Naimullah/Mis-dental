<?php

namespace App\Policies;

use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Clinics\ClinicManagementAccess;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** A line is an amount, so every action also needs the sensitive payroll permission. */
final class PayrollItemPolicy
{
    public const ACTIONS = [
        'view' => Permission::VIEW_PAYROLL_ITEMS,
        'create' => Permission::CREATE_PAYROLL_ITEMS,
        'update' => Permission::UPDATE_PAYROLL_ITEMS,
    ];

    public function __construct(private readonly ClinicManagementAccess $access, private readonly PayrollPolicy $payrolls) {}

    public function allows(?User $actor, Clinic $clinic, string $action): bool
    {
        if ($actor === null || ! isset(self::ACTIONS[$action]) || ! $this->payrolls->allows($actor, $clinic, 'view_sensitive')) {
            return false;
        }
        try {
            foreach (array_unique(['view', $action]) as $key) {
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
