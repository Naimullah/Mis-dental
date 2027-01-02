<?php

namespace App\Policies;

use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Clinics\ClinicManagementAccess;
use Symfony\Component\HttpKernel\Exception\HttpException;


final class NotificationTemplatePolicy
{
    private const ACTIONS = [
        'view' => Permission::VIEW_NOTIFICATION_TEMPLATES,
        'create' => Permission::CREATE_NOTIFICATION_TEMPLATES,
        'update' => Permission::UPDATE_NOTIFICATION_TEMPLATES,
        'archive' => Permission::ARCHIVE_NOTIFICATION_TEMPLATES,
        'restore' => Permission::RESTORE_NOTIFICATION_TEMPLATES,
    ];

    public function __construct(private readonly ClinicManagementAccess $clinics) {}

    public function allows(?User $actor, Clinic $clinic, string $action): bool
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

        return true;
    }

    /** @return array<string,bool> */
    public function abilities(?User $actor, Clinic $clinic): array
    {
        $abilities = [];
        foreach (array_keys(self::ACTIONS) as $action) {
            $abilities[$action] = $this->allows($actor, $clinic, $action);
        }

        return $abilities;
    }
}
