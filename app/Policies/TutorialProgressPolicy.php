<?php

namespace App\Policies;

use App\Models\Permissions\Permission as P;
use App\Models\Users\User;
use Illuminate\Support\Facades\DB;

final class TutorialProgressPolicy
{
    private const GRANTS = [
        'view' => P::VIEW_TUTORIAL_PROGRESS,
        'create' => P::CREATE_TUTORIAL_PROGRESS,
        'update' => P::UPDATE_TUTORIAL_PROGRESS,
        'archive' => P::ARCHIVE_TUTORIAL_PROGRESS,
        'restore' => P::RESTORE_TUTORIAL_PROGRESS,
    ];

    public function clinic(?User $actor): ?int
    {
        if (! $actor || ! $actor->is_active || ! $actor->isPlatform()) {
            return null;
        }
        $map = config('tutorial-progress.clinics');
        $id = is_array($map) ? ($map[$actor->id] ?? null) : null;

        return is_int($id) && $id > 0 && $actor->can(P::VIEW_TUTORIAL_PROGRESS)
            && DB::table('clinics')->where('id', $id)->where('status', 'active')->exists() ? $id : null;
    }

    public function allows(?User $actor, string $action): bool
    {
        return $actor && isset(self::GRANTS[$action]) && $this->clinic($actor) !== null
            && $actor->can(self::GRANTS[$action]);
    }

    public function authorize(User $actor, string $action): int
    {
        $id = $this->clinic($actor);
        abort_unless($id !== null && isset(self::GRANTS[$action]) && $actor->can(self::GRANTS[$action]), 403);

        return $id;
    }

    /** @return array<string,bool> */
    public function abilities(User $actor): array
    {
        $this->authorize($actor, 'view');

        return array_map(fn (string $code): bool => $actor->can($code), self::GRANTS);
    }
}
