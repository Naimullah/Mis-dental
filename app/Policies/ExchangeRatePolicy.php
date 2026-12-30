<?php

namespace App\Policies;

use App\Enums\ClinicStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

final class ExchangeRatePolicy
{
    private const ACTIONS = [
        'view' => Permission::VIEW_EXCHANGE_RATES,
        'create' => Permission::CREATE_EXCHANGE_RATES,
        'update' => Permission::UPDATE_EXCHANGE_RATES,
        'archive' => Permission::ARCHIVE_EXCHANGE_RATES,
        'restore' => Permission::RESTORE_EXCHANGE_RATES,
    ];

    public function __construct(private readonly BranchMembershipAccess $branches) {}

    public function canViewClinic(?User $actor, Clinic $clinic): bool
    {
        if ($actor?->scope !== 'clinic' || ! $actor->is_active || $clinic->status !== ClinicStatus::Active) {
            return false;
        }

        return ClinicBranch::query()->where('clinic_id', $clinic->id)
            ->whereHas('memberships', fn ($query) => $query->where('user_id', $actor->id))
            ->get()->contains(fn (ClinicBranch $branch): bool => in_array(
                Permission::VIEW_CLINIC_EXCHANGE_RATES, $this->branches->permissions($actor, $branch), true
            ));
    }

    /** Every platform action also requires platform view access. */
    public function allows(?User $actor, string $action): bool
    {
        return $actor !== null && isset(self::ACTIONS[$action]) && $actor->scope === 'platform' && $actor->is_active
            && $actor->can(Permission::VIEW_EXCHANGE_RATES) && $actor->can(self::ACTIONS[$action]);
    }

    public function authorize(?User $actor, string $action): void
    {
        abort_unless($this->allows($actor, $action), 403);
    }

    /** @return array{create: bool, update: bool, archive: bool, restore: bool} */
    public function abilities(?User $actor): array
    {
        return ['create' => $this->allows($actor, 'create'), 'update' => $this->allows($actor, 'update'),
            'archive' => $this->allows($actor, 'archive'), 'restore' => $this->allows($actor, 'restore')];
    }
}
