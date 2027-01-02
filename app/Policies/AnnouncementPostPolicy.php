<?php

namespace App\Policies;

use App\Models\Announcements\AnnouncementPost;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class AnnouncementPostPolicy
{
    /** @return array{clinic:int,branches:list<int>,wide:bool}|null */
    public function assignment(?User $actor): ?array
    {
        if (! $actor || ! $actor->isPlatform() || ! $actor->is_active || ! $actor->can(Permission::VIEW_ANNOUNCEMENTS)) {
            return null;
        }
        $map = config('announcements.administrators');
        $scope = is_array($map) ? ($map[$actor->id] ?? null) : null;
        if (! is_array($scope) || ! is_int($scope['clinic'] ?? null) || $scope['clinic'] <= 0
            || ! is_array($scope['branches'] ?? null) || ! array_is_list($scope['branches'])) {
            return null;
        }
        $branches = array_values(array_filter($scope['branches'], fn ($id) => is_int($id) && $id > 0));
        $wide = ($scope['wide'] ?? false) === true;
        if ($branches !== $scope['branches'] || (! $wide && ! $branches)) {
            return null;
        }

        return ['clinic' => $scope['clinic'], 'branches' => $branches, 'wide' => $wide];
    }

    /** @return array{clinic:int,branches:list<int>,wide:bool} */
    public function authorize(User $actor, Clinic $clinic, string $action = 'view'): array
    {
        $scope = $this->assignment($actor);
        $grant = match ($action) {
            'view' => Permission::VIEW_ANNOUNCEMENTS,
            'create' => Permission::CREATE_ANNOUNCEMENT_POSTS,
            'update' => Permission::UPDATE_ANNOUNCEMENT_POSTS,
            'translate' => Permission::MANAGE_ANNOUNCEMENTS,
            default => throw new AuthorizationException,
        };
        if (! $scope || $scope['clinic'] !== $clinic->id || ! $actor->can($grant)) {
            throw new AuthorizationException;
        }
        $scope['branches'] = array_values(DB::table('clinic_branches')->where('clinic_id', $clinic->id)
            ->whereIn('id', $scope['branches'])->whereNotIn('status', ['closed', 'suspended'])
            ->pluck('id')->map(fn ($id): int => (int) $id)->all());
        if (! $scope['wide'] && ! $scope['branches']) {
            throw new AuthorizationException;
        }

        return $scope;
    }

    public function audience(User $actor, Clinic $clinic, ?int $branch): void
    {
        $scope = $this->authorize($actor, $clinic);
        if ($branch === null ? ! $scope['wide'] : ! in_array($branch, $scope['branches'], true)) {
            throw new AuthorizationException;
        }
    }

    /** @return Builder<AnnouncementPost> */
    public function visible(User $actor, Clinic $clinic): Builder
    {
        $scope = $this->authorize($actor, $clinic);

        return AnnouncementPost::query()->where('clinic_id', $clinic->id)
            ->where(function (Builder $query) use ($scope): void {
                $query->whereIn('branch_id', $scope['branches']);
                if ($scope['wide']) {
                    $query->orWhereNull('branch_id');
                }
            });
    }
}
