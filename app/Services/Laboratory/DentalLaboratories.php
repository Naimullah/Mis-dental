<?php

namespace App\Services\Laboratory;

use App\Enums\DentalLaboratoryStatus;
use App\Models\Clinics\Clinic;
use App\Models\Laboratory\DentalLaboratory;
use App\Models\Users\User;
use App\Policies\DentalLaboratoryPolicy;
use App\Services\Audit\AuditTrail;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Writes for a clinic's dental laboratories. Each change and its audit record share one transaction;
 * the record holds the event only, never the typed values.
 */
final class DentalLaboratories
{
    /** Later tables that keep a laboratory from being archived, each keyed by clinic_id and laboratory_id. */
    private const CONSUMERS = ['laboratory_service_catalog', 'laboratory_cases', 'laboratory_invoices'];

    public function __construct(private readonly DentalLaboratoryPolicy $policy, private readonly AuditTrail $audit) {}

    /** @param array<string, mixed> $data */
    public function create(User $actor, Clinic $clinic, array $data): void
    {
        $this->policy->authorize($actor, $clinic, 'create');
        DB::transaction(function () use ($actor, $clinic, $data): void {
            $this->checkCountry($data['country_code']);
            $laboratory = new DentalLaboratory($data);
            $laboratory->forceFill(['clinic_id' => $clinic->id, 'code' => $data['code'], 'created_at' => now()->utc()->format('Y-m-d H:i:s')]);
            if ($laboratory->supplier_id !== null) {
                $this->checkSupplier($clinic, $laboratory->supplier_id);
            }
            $this->save($laboratory);
            $this->record($actor, $laboratory, 'created');
        });
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, Clinic $clinic, int $id, array $data): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        DB::transaction(function () use ($actor, $clinic, $id, $data): void {
            $laboratory = $this->locked($clinic, $id);
            $laboratory->fill($data);
            // A supplier or country retired later stays; only a newly chosen one is checked.
            if ($laboratory->isDirty('country_code')) {
                $this->checkCountry($laboratory->country_code);
            }
            if ($laboratory->isDirty('supplier_id') && $laboratory->supplier_id !== null) {
                $this->checkSupplier($clinic, $laboratory->supplier_id);
            }
            if ($laboratory->isDirty()) {
                $this->save($laboratory);
                $this->record($actor, $laboratory, 'updated');
            }
        });
    }

    public function transition(User $actor, Clinic $clinic, int $id, string $action): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        DB::transaction(function () use ($actor, $clinic, $id, $action): void {
            $laboratory = $this->locked($clinic, $id);
            $from = $laboratory->status;
            $to = $from->transition($action);
            if (! $to) {
                $this->fail('status', 'This laboratory status change is not allowed.');
            }
            $laboratory->status = $to;
            $this->save($laboratory);
            $log = $this->record($actor, $laboratory, $to === DentalLaboratoryStatus::Active ? 'activated' : 'deactivated');
            $this->audit->recordChanges($log, ['status' => [$from->value, $to->value]]);
        });
    }

    public function archive(User $actor, Clinic $clinic, int $id): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        DB::transaction(function () use ($actor, $clinic, $id): void {
            $laboratory = $this->locked($clinic, $id);
            if ($laboratory->status !== DentalLaboratoryStatus::Inactive) {
                $this->fail('status', 'Deactivate the laboratory before archiving it.');
            }
            if (in_array($id, config('dental_laboratories.held_ids'), true)
                || in_array($laboratory->code, config("dental_laboratories.protected_codes.{$clinic->id}", []), true)
                || $this->inUse($laboratory)) {
                $this->fail('status', 'This laboratory is protected or in use.');
            }
            if (! $laboratory->delete()) {
                throw new \RuntimeException('Dental laboratory archive cancelled.');
            }
            $this->record($actor, $laboratory, 'archived');
        });
    }

    public function restore(User $actor, Clinic $clinic, int $id): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        DB::transaction(function () use ($actor, $clinic, $id): void {
            $laboratory = DentalLaboratory::onlyTrashed()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
            // The code stays reserved while archived, so only the country can have changed.
            $this->checkCountry($laboratory->country_code);
            if (! $laboratory->restore()) {
                throw new \RuntimeException('Dental laboratory restore cancelled.');
            }
            $this->record($actor, $laboratory, 'restored');
        });
    }

    private function locked(Clinic $clinic, int $id): DentalLaboratory
    {
        return DentalLaboratory::where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
    }

    private function inUse(DentalLaboratory $laboratory): bool
    {
        foreach (self::CONSUMERS as $table) {
            if (Schema::hasTable($table) && DB::table($table)->where('clinic_id', $laboratory->clinic_id)
                ->where('laboratory_id', $laboratory->id)->exists()) {
                return true;
            }
        }

        return false;
    }

    private function checkCountry(string $code): void
    {
        $this->require(fn () => DB::table('countries')->where(['iso2' => $code, 'is_active' => true])->sharedLock()->first(),
            'country_code', 'Choose an active country.');
    }

    private function checkSupplier(Clinic $clinic, int $id): void
    {
        $this->require(fn () => DB::table('suppliers')->where(['id' => $id, 'clinic_id' => $clinic->id, 'status' => 'active'])
            ->whereNull('deleted_at')->sharedLock()->first(), 'supplier_id', 'Choose an active supplier of this clinic.');
    }

    /** @param Closure(): ?object $find */
    private function require(Closure $find, string $field, string $message): void
    {
        if ($find() === null) {
            $this->fail($field, $message);
        }
    }

    private function save(DentalLaboratory $laboratory): void
    {
        // A database exception can contain bound contact values. Never report the original SQL.
        try {
            if (! $laboratory->save()) {
                throw new \RuntimeException('Dental laboratory write cancelled.');
            }
        } catch (UniqueConstraintViolationException) {
            $this->duplicate();
        } catch (QueryException $exception) {
            // SQLite raises the replace guard before the unique constraint.
            if (str_contains((string) $exception->getPrevious()?->getMessage(), 'Dental laboratory already exists')) {
                $this->duplicate();
            }
            throw new \RuntimeException('Dental laboratory write failed.');
        }
    }

    private function duplicate(): never
    {
        $this->fail('code', 'This laboratory code is already reserved in this clinic.');
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
    }

    private function record(User $actor, DentalLaboratory $laboratory, string $event): string
    {
        return $this->audit->record('clinic.dental_laboratory_'.$event, 'dental_laboratory', $laboratory->id, $actor, clinicId: $laboratory->clinic_id);
    }
}
