<?php

namespace App\Policies;

use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Clinics\ClinicManagementAccess;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Table 154: clinic-scoped. An active clinic's administrator with the permission; default deny. Every action also
 * needs view. A platform account is never admitted.
 */
final class LaboratoryServiceTranslationPolicy
{
    private const ACTIONS = [
        'view' => Permission::VIEW_LABORATORY_SERVICE_TRANSLATIONS,
        'create' => Permission::CREATE_LABORATORY_SERVICE_TRANSLATIONS,
        'update' => Permission::UPDATE_LABORATORY_SERVICE_TRANSLATIONS,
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
