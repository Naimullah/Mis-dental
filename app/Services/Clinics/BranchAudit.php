<?php

namespace App\Services\Clinics;

use App\Models\Branches\ClinicBranch;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use DateTimeInterface;

/**
 * Branch events with their before and after values. The texts are branch details, not secrets, so the
 * values are kept. An event is written in the caller's transaction, tied to its clinic and branch.
 */
class BranchAudit
{
    /** Fields whose before and after values are recorded. */
    public const FIELDS = [
        'code', 'name', 'country_iso2', 'time_zone', 'currency_code', 'default_locale_code',
        'opened_on', 'legal_entity_id', 'status', 'is_main_branch',
    ];

    public function __construct(private readonly AuditTrail $audit) {}

    /** @return array<string, string|null> */
    public function snapshot(ClinicBranch $branch): array
    {
        $values = [];
        foreach (self::FIELDS as $field) {
            $value = $branch->{$field};
            $values[$field] = match (true) {
                $value === null => null,
                is_bool($value) => $value ? 'true' : 'false',
                $value instanceof DateTimeInterface => $value->format('Y-m-d'),
                $value instanceof \BackedEnum => (string) $value->value,
                default => (string) $value,
            };
        }

        return $values;
    }

    /**
     * @param  array<string, string|null>|null  $before  a snapshot taken before the change; none for a new branch
     * @param  array<string, array{0: string|null, 1: string|null}>  $extra  further fields of this event
     */
    public function record(
        string $action,
        User $actor,
        ClinicBranch $branch,
        ?array $before = null,
        array $extra = [],
        string $source = 'web',
    ): void {
        $logId = $this->audit->record(
            $action, 'clinic_branch', $branch->id, $actor,
            source: $source, clinicId: $branch->clinic_id, branchId: $branch->id,
        );

        $changes = [];
        foreach ($this->snapshot($branch) as $field => $after) {
            $changes[$field] = [$before[$field] ?? null, $after];
        }
        $this->audit->recordChanges($logId, [...$changes, ...$extra]);
    }
}
