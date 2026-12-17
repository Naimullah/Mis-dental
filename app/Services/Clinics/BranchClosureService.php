<?php

namespace App\Services\Clinics;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Models\Branches\BranchClosure;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** T02.06 branch closures: create and change future closures. There is no delete and no cancel. */
class BranchClosureService
{
    public const LOCAL_FORMAT = 'Y-m-d\TH:i';

    public const UTC_FORMAT = 'Y-m-d H:i:s';

    public function __construct(private readonly AuditTrail $audit) {}

    /** @param array{starts_at: string, ends_at: string, reason: string} $input */
    public function create(User $actor, Clinic $clinic, ClinicBranch $branch, array $input): BranchClosure
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_BRANCH_CLOSURES);

        return DB::transaction(function () use ($actor, $clinic, $branch, $input): BranchClosure {
            $branch = $this->lockOpenBranch($clinic, $branch);
            [$starts, $ends] = $this->period($branch, $input);
            $this->assertFree($branch, $starts, $ends, null);

            $closure = $branch->closures()->make(['starts_at' => $starts, 'ends_at' => $ends, 'reason' => $input['reason']]);
            $closure->clinic_id = $branch->clinic_id;
            $closure->created_by = $actor->id;
            $this->save($closure);
            $this->audit->record('branch.closure_created', 'branch_closure', $closure->id, $actor, clinicId: $branch->clinic_id);

            return $closure;
        });
    }

    /** @param array{starts_at: string, ends_at: string, reason: string} $input */
    public function update(User $actor, Clinic $clinic, ClinicBranch $branch, BranchClosure $closure, array $input): BranchClosure
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_BRANCH_CLOSURES);

        return DB::transaction(function () use ($actor, $clinic, $branch, $closure, $input): BranchClosure {
            $branch = $this->lockOpenBranch($clinic, $branch);
            $closure = $branch->closures()->where('clinic_id', $branch->clinic_id)->lockForUpdate()->findOrFail($closure->id);
            if (! $closure->starts_at->greaterThan($this->now())) {
                throw ValidationException::withMessages(['status' => __('A closure that has started cannot be changed.')]);
            }
            [$starts, $ends] = $this->period($branch, $input);
            if ($starts->equalTo($closure->starts_at) && $ends->equalTo($closure->ends_at) && $input['reason'] === $closure->reason) {
                return $closure;
            }
            $this->assertFree($branch, $starts, $ends, $closure->id);

            $closure->fill(['starts_at' => $starts, 'ends_at' => $ends, 'reason' => $input['reason']]);
            $this->save($closure);
            $this->audit->record('branch.closure_updated', 'branch_closure', $closure->id, $actor, clinicId: $branch->clinic_id);

            return $closure;
        });
    }

    /** The reference time used for every rule of one request. */
    public function now(): CarbonImmutable
    {
        return now()->utc()->toImmutable()->startOfMinute();
    }

    /** Local wall-clock text for a stored UTC time. */
    public static function local(CarbonImmutable $utc, ?string $zone): string
    {
        return $utc->setTimezone($zone ?? 'UTC')->format(self::LOCAL_FORMAT);
    }

    private function lockOpenBranch(Clinic $clinic, ClinicBranch $branch): ClinicBranch
    {
        $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
        if ($clinic->status === ClinicStatus::Closed) {
            throw ValidationException::withMessages(['status' => __('A closed clinic cannot be changed.')]);
        }
        $branch = $clinic->branches()->lockForUpdate()->findOrFail($branch->id);
        if ($branch->status === BranchStatus::Closed) {
            throw ValidationException::withMessages(['status' => __('A closed branch cannot be changed.')]);
        }

        return $branch;
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} UTC start and end */
    private function period(ClinicBranch $branch, array $input): array
    {
        if ($branch->time_zone === null) {
            throw ValidationException::withMessages(['starts_at' => __('Set the branch time zone before scheduling a closure.')]);
        }
        $starts = $this->toUtc($branch->time_zone, $input['starts_at'], 'starts_at');
        $ends = $this->toUtc($branch->time_zone, $input['ends_at'], 'ends_at');
        if ($starts->lessThan($this->now())) {
            throw ValidationException::withMessages(['starts_at' => __('A closure cannot start in the past.')]);
        }
        if (! $ends->greaterThan($starts)) {
            throw ValidationException::withMessages(['ends_at' => __('The end must be later than the start.')]);
        }

        return [$starts, $ends];
    }

    /**
     * Convert branch wall-clock time to UTC. A time skipped or repeated by a daylight-saving
     * change has no single meaning, so it is refused instead of guessed.
     */
    private function toUtc(string $zoneName, string $local, string $field): CarbonImmutable
    {
        $zone = new DateTimeZone($zoneName);
        $naive = CarbonImmutable::createFromFormat(self::LOCAL_FORMAT, $local, 'UTC')->getTimestamp();
        $offsetAt = fn (int $timestamp): int => $zone->getOffset(new DateTimeImmutable('@'.$timestamp));
        $valid = array_values(array_filter(
            array_unique([$offsetAt($naive - 86400), $offsetAt($naive + 86400)]),
            fn (int $offset): bool => $offsetAt($naive - $offset) === $offset,
        ));
        if (count($valid) === 0) {
            throw ValidationException::withMessages([$field => __('This local time does not exist because of a daylight-saving change. Choose another time.')]);
        }
        if (count($valid) > 1) {
            throw ValidationException::withMessages([$field => __('This local time occurs twice because of a daylight-saving change. Choose another time.')]);
        }

        return CarbonImmutable::createFromTimestampUTC($naive - $valid[0]);
    }

    private function assertFree(ClinicBranch $branch, CarbonImmutable $starts, CarbonImmutable $ends, ?int $ignoreId): void
    {
        $overlap = $branch->closures()->where('clinic_id', $branch->clinic_id)
            ->where('starts_at', '<', $ends->format(self::UTC_FORMAT))
            ->where('ends_at', '>', $starts->format(self::UTC_FORMAT))
            ->when($ignoreId !== null, fn ($query) => $query->where('id', '<>', $ignoreId))
            ->exists();
        if ($overlap) {
            throw $this->overlap();
        }
    }

    /** The database also rejects overlaps, which covers two requests racing past the check above. */
    private function save(BranchClosure $closure): void
    {
        try {
            $closure->save();
        } catch (QueryException $exception) {
            if (str_contains($exception->getMessage(), 'overlaps an existing closure') || $exception->getCode() === '23P01') {
                throw $this->overlap();
            }
            throw $exception;
        }
    }

    private function overlap(): ValidationException
    {
        return ValidationException::withMessages(['starts_at' => __('The closure overlaps another closure of this branch.')]);
    }
}
