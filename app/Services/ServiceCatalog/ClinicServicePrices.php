<?php

namespace App\Services\ServiceCatalog;

use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\ClinicServices\ClinicService;
use App\Models\ClinicServices\ClinicServicePrice;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Table 47: list, add, correct, deactivate, end and remove a clinic service's prices.
 * A new price never starts in the past; a started price only receives an end date; an inactive
 * clinic service takes no new or changed price. "Today" is the UTC date.
 */
class ClinicServicePrices
{
    private const PHASES = ['upcoming', 'current', 'ended', 'inactive'];

    public function __construct(private readonly AuditTrail $audit) {}

    public static function today(): string
    {
        return now()->utc()->toDateString();
    }

    public function filters(Request $request): array
    {
        return $request->validate([
            'currency' => ['nullable', 'string', 'size:3'],
            'phase' => ['nullable', Rule::in(self::PHASES)],
            'sort' => ['sometimes', Rule::in(['effective_from', 'currency_code', 'unit_price'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
        ]) + ['currency' => null, 'phase' => null, 'sort' => 'effective_from', 'direction' => 'desc'];
    }

    public function paginate(ClinicService $service, array $filters): LengthAwarePaginator
    {
        $today = self::today();
        $decimals = DB::table('currencies')->pluck('minor_units', 'code');
        $query = ClinicServicePrice::query()->where('clinic_service_id', $service->id);
        if ($filters['currency'] !== null) {
            $query->where('currency_code', $filters['currency']);
        }
        match ($filters['phase']) {
            'upcoming' => $query->where('is_active', true)->where('effective_from', '>', $today),
            'current' => $query->where('is_active', true)->where('effective_from', '<=', $today)
                ->where(fn ($open) => $open->whereNull('effective_to')->orWhere('effective_to', '>', $today)),
            'ended' => $query->where('is_active', true)->where('effective_to', '<=', $today),
            'inactive' => $query->where('is_active', false),
            default => null,
        };

        return $query->orderBy($filters['sort'], $filters['direction'])->orderBy('id', $filters['direction'])
            ->paginate(20)->withQueryString()
            ->through(fn (ClinicServicePrice $row): array => [
                ...$row->only(['id', 'currency_code', 'effective_from', 'effective_to', 'is_active']),
                'unit_price' => number_format((float) $row->unit_price, min(4, (int) ($decimals[$row->currency_code] ?? 4)), '.', ''),
                'phase' => match (true) {
                    ! $row->is_active => 'inactive',
                    $row->effective_from > $today => 'upcoming',
                    $row->effective_to !== null && $row->effective_to <= $today => 'ended',
                    default => 'current',
                },
                'started' => $row->effective_from <= $today,
            ]);
    }

    /** @param array<string, mixed> $input validated by SaveClinicServicePriceRequest */
    public function create(User $actor, Clinic $clinic, int $serviceId, array $input): ClinicServicePrice
    {
        return $this->write($actor, $clinic, $serviceId, function (ClinicService $service) use ($actor, $input): ClinicServicePrice {
            $this->ensureServiceActive($service);
            $price = new ClinicServicePrice;
            $price->clinic_id = $service->clinic_id;
            $price->clinic_service_id = $service->id;
            $this->fill($price, $input);
            $this->persist($actor, $price, 'created', []);

            return $price;
        });
    }

    /** Corrections are for prices that have not started yet. */
    public function update(User $actor, Clinic $clinic, int $serviceId, int $id, array $input): void
    {
        $this->write($actor, $clinic, $serviceId, function (ClinicService $service) use ($actor, $id, $input): void {
            $this->ensureServiceActive($service);
            $price = $this->locked($service, $id);
            $this->ensureNotStarted($price);
            $before = $this->values($price);
            $this->fill($price, $input);
            if ($this->values($price) !== $before) {
                $this->persist($actor, $price, 'updated', $before);
            }
        });
    }

    public function setActive(User $actor, Clinic $clinic, int $serviceId, int $id, bool $active): void
    {
        $this->write($actor, $clinic, $serviceId, function (ClinicService $service) use ($actor, $id, $active): void {
            $price = $this->locked($service, $id);
            $this->ensureNotStarted($price);
            if ($price->is_active === $active) {
                return;
            }
            if ($active) {
                $this->ensureServiceActive($service);
            }
            $before = $this->values($price);
            $price->is_active = $active;
            if ($active) {
                $this->ensureNoOverlap($price);
            }
            $this->persist($actor, $price, $active ? 'reactivated' : 'deactivated', $before);
        });
    }

    public function end(User $actor, Clinic $clinic, int $serviceId, int $id, string $date): void
    {
        $this->write($actor, $clinic, $serviceId, function (ClinicService $service) use ($actor, $id, $date): void {
            $price = $this->locked($service, $id);
            if (! $price->is_active) {
                throw ValidationException::withMessages(['effective_to' => __('An inactive price cannot be ended.')]);
            }
            if ($price->effective_to !== null) {
                throw ValidationException::withMessages(['effective_to' => __('This price already has an end date.')]);
            }
            if ($date < self::today() || $date <= $price->effective_from) {
                throw ValidationException::withMessages(['effective_to' => __('The end date must be today or later, and after the start date.')]);
            }
            $before = $this->values($price);
            $price->effective_to = $date;
            $this->persist($actor, $price, 'ended', $before);
        });
    }

    public function remove(User $actor, Clinic $clinic, int $serviceId, int $id): void
    {
        $this->write($actor, $clinic, $serviceId, function (ClinicService $service) use ($actor, $id): void {
            $price = $this->locked($service, $id);
            $this->ensureNotStarted($price);
            $before = $this->values($price);
            if (! $price->delete()) {
                throw new RuntimeException('The price removal was cancelled.');
            }
            $this->record($actor, $price, 'removed', $before, []);
        });
    }

    private function write(User $actor, Clinic $clinic, int $serviceId, callable $operation): mixed
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_CLINIC_SERVICE_PRICES);

        return DB::transaction(function () use ($clinic, $serviceId, $operation): mixed {
            $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
            if ($clinic->status === ClinicStatus::Closed) {
                throw ValidationException::withMessages(['unit_price' => __('A closed clinic cannot be changed.')]);
            }

            return $operation(ClinicService::query()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($serviceId));
        });
    }

    private function locked(ClinicService $service, int $id): ClinicServicePrice
    {
        return ClinicServicePrice::query()->where('clinic_service_id', $service->id)->lockForUpdate()->findOrFail($id);
    }

    private function ensureServiceActive(ClinicService $service): void
    {
        if (! $service->is_active) {
            throw ValidationException::withMessages(['unit_price' => __('An inactive clinic service only has its prices ended or removed.')]);
        }
    }

    private function ensureNotStarted(ClinicServicePrice $price): void
    {
        if ($price->effective_from <= self::today()) {
            throw ValidationException::withMessages(['unit_price' => __('A price that has started cannot be changed or removed.')]);
        }
    }

    private function fill(ClinicServicePrice $price, array $input): void
    {
        $price->currency_code = $input['currency_code'];
        $price->unit_price = $input['unit_price'];
        $price->effective_from = $input['effective_from'];
        $price->effective_to = $input['effective_to'] ?? null;

        if ($price->effective_from < self::today()) {
            throw ValidationException::withMessages(['effective_from' => __('A price cannot start in the past.')]);
        }
        if ($price->effective_to !== null && $price->effective_to <= $price->effective_from) {
            throw ValidationException::withMessages(['effective_to' => __('The end must be later than the start.')]);
        }
        if ($price->is_active) {
            $this->ensureNoOverlap($price);
        }
    }

    private function ensureNoOverlap(ClinicServicePrice $price): void
    {
        $overlaps = ClinicServicePrice::query()
            ->where('clinic_service_id', $price->clinic_service_id)
            ->where('currency_code', $price->currency_code)
            ->where('is_active', true)
            ->when($price->exists, fn ($query) => $query->where('id', '<>', $price->id))
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', $price->effective_from))
            ->when($price->effective_to !== null, fn ($query) => $query->where('effective_from', '<', $price->effective_to))
            ->exists();
        if ($overlaps) {
            throw ValidationException::withMessages(['effective_from' => __('Another price already covers part of this period.')]);
        }
    }

    /** The recorded fields as text, the price in one fixed shape so "10" and 10.0 compare equal. */
    private function values(ClinicServicePrice $price): array
    {
        return [
            'currency_code' => $price->currency_code,
            'unit_price' => number_format((float) $price->unit_price, 4, '.', ''),
            'effective_from' => $price->effective_from,
            'effective_to' => $price->effective_to,
            'is_active' => $price->is_active ? '1' : '0',
        ];
    }

    private function persist(User $actor, ClinicServicePrice $price, string $event, array $before): void
    {
        if (! $price->save()) {
            throw new RuntimeException('The price write was cancelled.');
        }

        $this->record($actor, $price, $event, $before, $this->values($price));
    }

    private function record(User $actor, ClinicServicePrice $price, string $event, array $before, array $after): void
    {
        $changes = [];
        foreach (array_keys($before + $after) as $field) {
            if (($before[$field] ?? null) !== ($after[$field] ?? null)) {
                $changes[$field] = [$before[$field] ?? null, $after[$field] ?? null];
            }
        }

        $logId = $this->audit->record('clinic.service_price_'.$event, 'clinic_service_price', $price->id, $actor, clinicId: $price->clinic_id);
        $this->audit->recordChanges($logId, $changes);
    }
}
