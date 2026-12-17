<?php

namespace App\Services\ClinicRooms;

use App\Models\Branches\ClinicBranch;
use App\Models\ClinicRooms\ClinicRoom;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Rooms of one branch. Every operation needs an active membership of that branch granting the view permission and
 * the matching action permission; every query is limited to that clinic and branch. Rooms are archived and restored,
 * never deleted. Later tables that point at a room are checked before archiving.
 */
final class ClinicRoomService
{
    /** Later tables that reference a room, and the column that does. Unknown shapes fail closed. */
    private const DEPENDENTS = [
        'appointments' => 'room_id',
        'treatment_sessions' => 'room_id',
        'appointment_holds' => 'room_id',
    ];

    public function __construct(
        private readonly BranchMembershipAccess $access,
        private readonly AuditTrail $audit,
    ) {}

    /** @return Builder<ClinicRoom> */
    public function visible(User $actor, ClinicBranch $branch): Builder
    {
        $branch = $this->authorize($actor, $branch);

        return ClinicRoom::forBranch((int) $branch->clinic_id, (int) $branch->getKey());
    }

    /** Whether a room can take bookings now: active, not archived and its branch is not closed. */
    public function usable(int $clinicId, int $branchId, int $roomId): bool
    {
        return ClinicRoom::forBranch($clinicId, $branchId)->whereKey($roomId)->where('is_active', true)->exists()
            && ! ClinicBranch::query()->where('clinic_id', $clinicId)->whereKey($branchId)->where('status', 'closed')->exists();
    }

    /** @param array<string, mixed> $validated Input validated by ClinicRoomRequest. */
    public function create(User $actor, ClinicBranch $branch, array $validated): ClinicRoom
    {
        return DB::transaction(function () use ($actor, $branch, $validated): ClinicRoom {
            $branch = $this->authorize($actor, $branch, Permission::CREATE_CLINIC_ROOMS);

            $room = new ClinicRoom;
            $room->forceFill([
                'clinic_id' => $branch->clinic_id, 'branch_id' => $branch->getKey(), 'code' => $this->code($validated['code'] ?? null),
            ]);
            $room->fill($this->editable($validated));
            try {
                if (! $room->save()) {
                    throw new RuntimeException('Clinic room save failed.');
                }
            } catch (QueryException $error) {
                throw $this->translate($error);
            }
            $this->record($actor, $room, 'created', [
                'branch_id' => [null, (string) $room->branch_id], 'code' => [null, $room->code],
                'room_type' => [null, $room->room_type], 'is_active' => [null, $room->is_active ? '1' : '0'],
            ]);

            return $room;
        }, 3);
    }

    /** @param array<string, mixed> $validated Input validated by ClinicRoomRequest. */
    public function update(User $actor, ClinicBranch $branch, int $roomId, array $validated): ClinicRoom
    {
        return DB::transaction(function () use ($actor, $branch, $roomId, $validated): ClinicRoom {
            $branch = $this->authorize($actor, $branch, Permission::UPDATE_CLINIC_ROOMS);
            $room = ClinicRoom::forBranch((int) $branch->clinic_id, (int) $branch->getKey())->lockForUpdate()->findOrFail($roomId);

            $room->fill($this->editable($validated));
            $changes = [];
            foreach ($room->getDirty() as $field => $new) {
                $changes[$field] = $field === 'name' ? [null, 'changed'] : [(string) $this->old($room, $field), (string) (is_bool($new) ? (int) $new : $new)];
            }
            if ($changes === []) {
                return $room;
            }
            try {
                if (! $room->save()) {
                    throw new RuntimeException('Clinic room update failed.');
                }
            } catch (QueryException $error) {
                throw $this->translate($error);
            }
            $this->record($actor, $room, 'updated', $changes);

            return $room;
        }, 3);
    }

    public function archive(User $actor, ClinicBranch $branch, int $roomId): void
    {
        DB::transaction(function () use ($actor, $branch, $roomId): void {
            $branch = $this->authorize($actor, $branch, Permission::ARCHIVE_CLINIC_ROOMS);
            $room = ClinicRoom::forBranch((int) $branch->clinic_id, (int) $branch->getKey())->lockForUpdate()->findOrFail($roomId);
            if ($room->is_active) {
                throw ValidationException::withMessages(['room' => __('Make the room inactive before archiving it.')]);
            }
            if (ClinicRoomTranslationService::activeFor($room)->exists()) {
                throw ValidationException::withMessages(['room' => __('This room may still be in use.')]);
            }
            foreach (self::DEPENDENTS as $table => $column) {
                if (Schema::hasTable($table) && (! Schema::hasColumn($table, $column) || DB::table($table)->where($column, $roomId)->exists())) {
                    throw ValidationException::withMessages(['room' => __('This room may still be in use.')]);
                }
            }
            if (! $room->delete()) {
                throw new RuntimeException('Clinic room archive failed.');
            }
            $this->record($actor, $room, 'archived', []);
        }, 3);
    }

    public function restore(User $actor, ClinicBranch $branch, int $roomId): void
    {
        DB::transaction(function () use ($actor, $branch, $roomId): void {
            $branch = $this->authorize($actor, $branch, Permission::RESTORE_CLINIC_ROOMS);
            $room = ClinicRoom::forBranch((int) $branch->clinic_id, (int) $branch->getKey())->onlyTrashed()->lockForUpdate()->findOrFail($roomId);
            if (! $room->restore()) {
                throw new RuntimeException('Clinic room restore failed.');
            }
            $this->record($actor, $room, 'restored', []);
        }, 3);
    }

    /**
     * Checks the actor against this exact branch and returns the branch as stored. Memberships of suspended or closed
     * branches are not effective (BranchMembershipAccess), so such a branch takes no new or restored rooms.
     */
    private function authorize(User $actor, ClinicBranch $branch, string ...$required): ClinicBranch
    {
        $branch = ClinicBranch::query()->where('clinic_id', $branch->clinic_id)->whereKey($branch->getKey())->firstOrFail();
        abort_if(array_diff([Permission::VIEW_CLINIC_ROOMS, ...$required], $this->access->permissions($actor, $branch)) !== [], 403);

        return $branch;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function editable(array $validated): array
    {
        return array_intersect_key($validated, array_flip(['name', 'room_type', 'is_active']));
    }

    private function code(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            throw ValidationException::withMessages(['code' => __('Enter a valid room code.')]);
        }

        return $value;
    }

    private function old(ClinicRoom $room, string $field): mixed
    {
        $value = $room->getOriginal($field);

        return is_bool($value) ? (int) $value : $value;
    }

    private function translate(QueryException $error): \Throwable
    {
        $message = $error->getMessage();
        if (str_contains($message, 'UNIQUE constraint failed') || str_contains($message, 'identity already exists')) {
            return ValidationException::withMessages(['code' => __('This room code is already used in this clinic.')]);
        }

        return $error;
    }

    /** @param array<string, array{0: ?string, 1: ?string}> $changes Field names and codes only. */
    private function record(User $actor, ClinicRoom $room, string $event, array $changes): void
    {
        $eventId = $this->audit->record('clinic_room.'.$event, 'clinic_room', $room->getKey(), $actor, clinicId: (int) $room->clinic_id);
        $this->audit->recordChanges($eventId, ['branch_id' => [null, (string) $room->branch_id], ...$changes]);
    }
}
