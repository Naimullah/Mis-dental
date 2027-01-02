<?php

namespace App\Policies;

use App\Models\Announcements\AnnouncementPost;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission as P;
use App\Models\Users\User;
use Illuminate\Auth\Access\AuthorizationException;

final class AnnouncementTranslationPolicy
{
    private const GRANTS = [
        'view' => P::VIEW_ANNOUNCEMENT_TRANSLATIONS,
        'create' => P::CREATE_ANNOUNCEMENT_TRANSLATIONS,
        'update' => P::UPDATE_ANNOUNCEMENT_TRANSLATIONS,
        'remove' => P::REMOVE_ANNOUNCEMENT_TRANSLATIONS,
        'restore' => P::RESTORE_ANNOUNCEMENT_TRANSLATIONS,
    ];

    public function __construct(private AnnouncementPostPolicy $parents) {}

    /** @return array<string,bool> */
    public function abilities(User $actor, Clinic $clinic): array
    {
        $this->parents->authorize($actor, $clinic);
        if (! $actor->can(P::VIEW_ANNOUNCEMENT_TRANSLATIONS)) {
            throw new AuthorizationException;
        }

        return array_map(fn (string $code): bool => $actor->can($code), self::GRANTS);
    }

    public function post(User $actor, Clinic $clinic, int $id, string $action, bool $lock = false): AnnouncementPost
    {
        if (! ($this->abilities($actor, $clinic)[$action] ?? false)) {
            throw new AuthorizationException;
        }
        $query = $this->parents->visible($actor, $clinic);

        return ($lock ? $query->lockForUpdate() : $query)->findOrFail($id);
    }
}
