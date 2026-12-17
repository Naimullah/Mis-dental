<?php

namespace App\Services\ClinicRooms;

use App\Models\Branches\ClinicBranch;
use App\Models\ClinicRooms\ClinicRoom;
use App\Models\ClinicRooms\ClinicRoomTranslation;
use App\Models\Scopes\HidesRemoved;
use App\Models\Users\User;
use App\Policies\ClinicRoomTranslationPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ClinicRoomTranslationService
{
    public function __construct(private ClinicRoomService $rooms, private ClinicRoomTranslationPolicy $policy, private AuditTrail $audit) {}

    public static function activeFor(ClinicRoom $room): Builder
    {
        return ClinicRoomTranslation::query()->where(['clinic_id' => $room->clinic_id, 'room_id' => $room->id]);
    }

    public function editor(User $actor, ClinicBranch $branch, int $id, string $locale): array
    {
        $room = $this->rooms->visible($actor, $branch)->findOrFail($id);
        $abilities = $this->policy->authorize($actor, $branch, 'view');
        $locales = DB::table('locales')->where('is_active', true)->orderBy('code')->pluck('code');
        $rows = self::activeFor($room)->withoutGlobalScope(HidesRemoved::class)->orderBy('locale_code')
            ->get(['locale_code', 'display_name', 'deleted_at']);
        $names = $rows->whereNull('deleted_at')->whereInStrict('locale_code', $locales->all())->pluck('display_name', 'locale_code');
        $default = $room->clinic()->value('default_locale_code');

        return [
            'room' => $room->only(['code', 'name', 'room_type', 'is_active']),
            'abilities' => $abilities, 'roomTranslations' => $rows, 'roomLocales' => $locales,
            'displayName' => $names[$locale] ?? $names[$default] ?? $room->name,
        ];
    }

    public function change(User $actor, ClinicBranch $branch, int $id, string $action, array $data): void
    {
        DB::transaction(function () use ($actor, $branch, $id, $action, $data) {
            $this->policy->authorize($actor, $branch, $action);
            $room = $this->rooms->visible($actor, $branch)->lockForUpdate()->findOrFail($id);
            $code = $data['locale_code'];
            if ($action !== 'archive' && ! DB::table('locales')->where(['code' => $code, 'is_active' => true])->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['locale_code' => __('Select an active language.')]);
            }
            $query = self::activeFor($room)->withoutGlobalScope(HidesRemoved::class)->where('locale_code', $code);
            $row = $query->lockForUpdate()->first();
            if ($action === 'create') {
                if ($row) {
                    throw ValidationException::withMessages(['locale_code' => __('This language already exists for the room.')]);
                }
                $row = new ClinicRoomTranslation;
                $row->forceFill(['clinic_id' => $room->clinic_id, 'room_id' => $room->id, 'locale_code' => $code]);
            } else {
                abort_if(! $row, 404);
                if (($row->deleted_at !== null) !== ($action === 'restore')) {
                    throw ValidationException::withMessages(['locale_code' => __('Room translation status changed. Reload the page.')]);
                }
            }
            $event = match ($action) {
                'create' => 'created','update' => 'updated','archive' => 'archived','restore' => 'restored',
            };
            if (in_array($action, ['create', 'update'], true)) {
                $row->display_name = $data['display_name'];
            } else {
                $row->deleted_at = $action === 'archive' ? now() : null;
            }
            if (! $row->isDirty()) {
                return;
            }
            throw_unless($row->save(), new \RuntimeException('Room translation save failed.'));
            $auditId = $this->audit->record('clinic_room_translation.'.$event, 'clinic_room_translation', $id, $actor, clinicId: $room->clinic_id);
            $this->audit->recordChanges($auditId, ['locale_code' => [null, $code], 'branch_id' => [null, (string) $branch->id]]);
        }, 3);
    }
}
