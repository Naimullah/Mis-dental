<?php

namespace App\Services\Laboratory;

use App\Models\Clinics\Clinic;
use App\Models\Laboratory\LaboratoryService;
use App\Models\Users\User;
use App\Policies\LaboratoryServicePolicy;
use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Writes for the laboratory service catalog. A price is never rounded: more decimals than the currency
 * allows are refused. Each change and its audit record share one transaction.
 */
final class LaboratoryServices
{
    /** Later tables that keep a service from being archived, as table => service column. */
    private const CONSUMERS = ['laboratory_case_items' => 'lab_service_id'];

    public function __construct(private readonly LaboratoryServicePolicy $policy, private readonly AuditTrail $audit, private readonly LaboratoryServiceTranslations $translations) {}

    /** @param array<string, mixed> $data */
    public function create(User $actor, Clinic $clinic, array $data): void
    {
        $this->policy->authorize($actor, $clinic, 'create');
        DB::transaction(function () use ($actor, $clinic, $data): void {
            if (! DB::table('dental_laboratories')->where(['id' => $data['laboratory_id'], 'clinic_id' => $clinic->id, 'status' => 'active'])
                ->whereNull('deleted_at')->sharedLock()->first()) {
                $this->fail('laboratory_id', 'Choose an active laboratory of this clinic.');
            }
            $this->checkCurrency($data['currency_code'], 'currency_code');
            $this->checkDecimals($data['default_price'], $data['currency_code']);
            $service = new LaboratoryService($this->values($data));
            $service->forceFill(['clinic_id' => $clinic->id, 'laboratory_id' => (int) $data['laboratory_id'], 'code' => $data['code']]);
            $this->save($service);
            $this->assertStored($service);
            $log = $this->record($actor, $service, 'created');
            $this->audit->recordChanges($log, ['default_price' => [null, $service->default_price], 'currency_code' => [null, $service->currency_code]]);
            $this->translations->apply($actor, $clinic, $service, $data['translations'] ?? []);
        });
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, Clinic $clinic, int $id, array $data): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        DB::transaction(function () use ($actor, $clinic, $id, $data): void {
            $service = $this->locked($clinic, $id);
            $old = ['default_price' => $service->default_price, 'currency_code' => $service->currency_code];
            $service->fill($this->values($data));
            // A currency retired later stays; only a newly chosen one is checked.
            if ($service->isDirty('currency_code')) {
                $this->checkCurrency($service->currency_code, 'currency_code');
            }
            if ($service->isDirty(['default_price', 'currency_code'])) {
                $this->checkDecimals($data['default_price'], $service->currency_code);
            }
            if (! $service->isDirty()) {
                $this->translations->apply($actor, $clinic, $service, $data['translations'] ?? []);

                return;
            }
            $changes = [];
            foreach (array_keys($old) as $field) {
                if ($service->isDirty($field)) {
                    $changes[$field] = [$old[$field], (string) $service->getAttribute($field)];
                }
            }
            $this->save($service);
            $this->assertStored($service);
            $log = $this->record($actor, $service, 'updated');
            if ($changes !== []) {
                $this->audit->recordChanges($log, $changes);
            }
            $this->translations->apply($actor, $clinic, $service, $data['translations'] ?? []);
        });
    }

    public function transition(User $actor, Clinic $clinic, int $id, string $action): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        DB::transaction(function () use ($actor, $clinic, $id, $action): void {
            $service = $this->locked($clinic, $id);
            $to = $action === 'activate';
            if ($service->is_active === $to) {
                $this->fail('status', 'This service status change is not allowed.');
            }
            $service->is_active = $to;
            $this->save($service);
            $log = $this->record($actor, $service, $to ? 'activated' : 'deactivated');
            $this->audit->recordChanges($log, ['is_active' => [$to ? '0' : '1', $to ? '1' : '0']]);
        });
    }

    public function archive(User $actor, Clinic $clinic, int $id): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        DB::transaction(function () use ($actor, $clinic, $id): void {
            $service = $this->locked($clinic, $id);
            if ($service->is_active) {
                $this->fail('status', 'Deactivate the service before archiving it.');
            }
            if (in_array($id, config('laboratory_services.held_ids'), true)
                || in_array($service->code, config("laboratory_services.protected_codes.{$clinic->id}", []), true)
                || $this->inUse($service)) {
                $this->fail('status', 'This service is protected or in use.');
            }
            if (! $service->delete()) {
                throw new \RuntimeException('Laboratory service archive cancelled.');
            }
            $this->record($actor, $service, 'archived');
        });
    }

    public function restore(User $actor, Clinic $clinic, int $id): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        DB::transaction(function () use ($actor, $clinic, $id): void {
            $service = LaboratoryService::onlyTrashed()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
            // The code stays reserved while archived, so only the currency can have changed.
            $this->checkCurrency($service->currency_code, 'status');
            if (! $service->restore()) {
                throw new \RuntimeException('Laboratory service restore cancelled.');
            }
            $this->record($actor, $service, 'restored');
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{name: string, default_price: string, currency_code: string}
     */
    private function values(array $data): array
    {
        return [
            'name' => $data['name'], 'currency_code' => $data['currency_code'],
            'default_price' => (string) BigDecimal::of((string) $data['default_price'])->toScale(4, RoundingMode::Unnecessary),
        ];
    }

    private function locked(Clinic $clinic, int $id): LaboratoryService
    {
        return LaboratoryService::where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
    }

    private function inUse(LaboratoryService $service): bool
    {
        foreach (self::CONSUMERS as $table => $column) {
            if (Schema::hasTable($table) && DB::table($table)->where('clinic_id', $service->clinic_id)
                ->where($column, $service->id)->exists()) {
                return true;
            }
        }

        return false;
    }

    private function checkCurrency(string $code, string $field): void
    {
        if (! DB::table('currencies')->where(['code' => $code, 'is_active' => true])->sharedLock()->first()) {
            $this->fail($field, 'Choose an active currency.');
        }
    }

    private function checkDecimals(string $price, string $currency): void
    {
        $allowed = (int) DB::table('currencies')->where('code', $currency)->value('minor_units');
        if (strlen(rtrim(explode('.', $price.'.')[1], '0')) > $allowed) {
            $this->fail('default_price', 'This currency does not allow that many decimal places.');
        }
    }

    /** Refuse silent precision loss on SQLite's numeric storage. */
    private function assertStored(LaboratoryService $service): void
    {
        if (LaboratoryService::findOrFail($service->id)->default_price !== $service->default_price) {
            $this->fail('default_price', 'This price cannot be stored exactly.');
        }
    }

    private function save(LaboratoryService $service): void
    {
        try {
            if (! $service->save()) {
                throw new \RuntimeException('Laboratory service write cancelled.');
            }
        } catch (UniqueConstraintViolationException) {
            $this->duplicate();
        } catch (QueryException $exception) {
            // SQLite raises the replace guard before the unique constraint.
            if (str_contains((string) $exception->getPrevious()?->getMessage(), 'Laboratory service already exists')) {
                $this->duplicate();
            }
            throw $exception;
        }
    }

    private function duplicate(): never
    {
        $this->fail('code', 'This service code is already reserved in this clinic.');
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
    }

    private function record(User $actor, LaboratoryService $service, string $event): string
    {
        return $this->audit->record('clinic.laboratory_service_'.$event, 'laboratory_service', $service->id, $actor, clinicId: $service->clinic_id);
    }
}
