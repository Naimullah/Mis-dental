<?php

namespace App\Services\ToothStatusCodes;

use App\Http\Requests\ToothStatusCodes\ToothStatusCodeRequest;
use App\Models\ToothStatusCodes\ToothStatusCode;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The tooth status code catalog. Every action authorizes through the Gate policy, runs in one transaction and writes
 * one signed audit event with the code, English name and active flag (no free text). The clinical review rule: a code
 * can be active, and a name can change, only when the exact code and name pair is listed in
 * config/tooth-status-codes.php. Archive needs an inactive, unprotected code that no tooth status uses (the check fails
 * closed when the later patient_tooth_events table has an unexpected shape); restore returns the code inactive.
 */
final class ToothStatusCodeCatalog
{
    public function __construct(private readonly AuditTrail $audit) {}

    /** @param array<string, mixed> $input */
    public function save(User $actor, ?int $id, array $input): ToothStatusCode
    {
        Gate::forUser($actor)->authorize($id === null ? 'create' : 'update', ToothStatusCode::class);

        try {
            return DB::transaction(function () use ($actor, $id, $input): ToothStatusCode {
                $data = Validator::make(ToothStatusCodeRequest::normalize($input), ToothStatusCodeRequest::constraints($id === null))->validate();
                $row = $id === null ? new ToothStatusCode : ToothStatusCode::lockForUpdate()->findOrFail($id);
                $row->fill($data);
                if (($row->is_active || ($row->exists && $row->isDirty('english_name')))
                    && (config('tooth-status-codes.reviewed_labels', [])[$row->code] ?? null) !== $row->english_name) {
                    throw ValidationException::withMessages(['english_name' => __('This code and label require clinical review.')]);
                }
                $creating = ! $row->exists;
                $changes = [];
                // A new row records all three fields, including the default inactive flag, which is not "dirty".
                foreach ($creating ? $row->only(['code', 'english_name', 'is_active']) : $row->getDirty() as $field => $value) {
                    $changes[$field] = [$creating ? null : $this->text($row->getOriginal($field)), $this->text($value)];
                }
                if ($changes === []) {
                    return $row;
                }
                if (! $row->save()) {
                    throw new RuntimeException('Tooth status code save failed.');
                }
                $this->record($actor, $row, $id === null ? 'created' : 'updated', $changes);

                return $row;
            }, 3);
        } catch (QueryException $error) {
            if ($id === null && str_contains($error->getMessage(), 'Tooth status code identity already exists')) {
                throw ValidationException::withMessages(['code' => __('This code is already reserved.')]);
            }
            throw $error;
        }
    }

    public function archive(User $actor, int $id): void
    {
        Gate::forUser($actor)->authorize('delete', ToothStatusCode::class);
        DB::transaction(function () use ($actor, $id): void {
            $row = ToothStatusCode::lockForUpdate()->findOrFail($id);
            if ($row->is_active || in_array($row->code, ToothStatusCode::PROTECTED_CODES, true)) {
                throw ValidationException::withMessages(['tooth_status' => __('Active or protected codes cannot be archived.')]);
            }
            try {
                // A database trigger protects every clinic without exposing patient rows to the platform.
                if (Schema::hasTable('patient_tooth_events') && ! $this->hasArchiveGuard()) {
                    throw ValidationException::withMessages(['tooth_status' => __('This code may still be in use.')]);
                }
                if (! $row->delete()) {
                    throw new RuntimeException('Archive failed.');
                }
            } catch (QueryException $error) {
                if (str_contains($error->getMessage(), 'Referenced tooth status')) {
                    throw ValidationException::withMessages(['tooth_status' => __('This code may still be in use.')]);
                }
                throw $error;
            }
            $this->record($actor, $row, 'archived', []);
        }, 3);
    }

    public function restore(User $actor, int $id): void
    {
        Gate::forUser($actor)->authorize('restore', ToothStatusCode::class);
        DB::transaction(function () use ($actor, $id): void {
            $row = ToothStatusCode::onlyTrashed()->lockForUpdate()->findOrFail($id);
            if ($row->is_active || ToothStatusCode::withTrashed()->where('code', $row->code)->whereKeyNot($id)->exists()) {
                throw ValidationException::withMessages(['tooth_status' => __('This code cannot be restored.')]);
            }
            if (! $row->restore()) {
                throw new RuntimeException('Restore failed.');
            }
            $this->record($actor, $row, 'restored', []);
        }, 3);
    }

    private function hasArchiveGuard(): bool
    {
        return DB::getDriverName() === 'sqlite'
            && Schema::hasColumn('patient_tooth_events', 'tooth_status_code')
            && DB::table('sqlite_master')->where([
                'type' => 'trigger', 'tbl_name' => 'tooth_status_codes', 'name' => 'tooth_status_codes_retain_used',
            ])->exists();
    }

    private function text(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_bool($value) => $value ? '1' : '0',
            default => (string) $value,
        };
    }

    /** @param array<string, array{0: ?string, 1: ?string}> $changes Code, English name and active flag only. */
    private function record(User $actor, ToothStatusCode $row, string $action, array $changes): void
    {
        $event = $this->audit->record('tooth_status_code.'.$action, 'tooth_status_code', $row->getKey(), $actor);
        $this->audit->recordChanges($event, array_intersect_key($changes, array_flip(['code', 'english_name', 'is_active'])));
    }
}
