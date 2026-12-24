<?php

namespace App\Services\DocumentNumberSequences;

use App\Enums\BranchStatus;
use App\Enums\DocumentType;
use App\Models\Branches\ClinicBranch;
use App\Models\DocumentNumberingPolicies\DocumentNumberingPolicy;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use OverflowException;

/**
 * The only writer of `document_number_sequences`. Called by the finance services (which authorize their own action)
 * inside the transaction that creates the document, so a failed document gives its number back and numbers never skip
 * on failure. The applicable policy is the branch's own active policy for the document type, else the clinic-wide
 * active one; none means no number. The counter period is `ALL` (the policy never restarts) or the year of the
 * document's moment in the branch's time zone (the policy restarts yearly); a new year starts again at 1. One atomic
 * statement advances the counter; the database refuses anything but +1 and refuses counters of inactive policies. A
 * counter that would outgrow the policy's number width is refused rather than printing a longer number. Only the
 * creation of a counter is audited (signed, ids and period only): the issuing document is the evidence of each number.
 * Each call issues a new number, so a caller must call it once per document and store the result; issued numbers are
 * never changed or renumbered here.
 */
final class DocumentNumberAllocator
{
    private const LIMIT = '9223372036854775807';

    public function __construct(private readonly AuditTrail $audit) {}

    /** @return string The printed number, for example INV-2026-000007. */
    public function allocate(int $clinicId, int $branchId, DocumentType $type, CarbonInterface $at, ?User $actor = null): string
    {
        $connection = DB::connection();
        if ($connection->transactionLevel() === 0) {
            throw new LogicException('Document numbers must be allocated inside the document transaction.');
        }
        if ($connection->getDriverName() !== 'sqlite') {
            throw new LogicException('Unsupported document numbering database.');
        }

        $branch = ClinicBranch::query()->where('clinic_id', $clinicId)->whereKey($branchId)->firstOrFail();
        if ($branch->status === BranchStatus::Closed) {
            throw new DomainException('A closed branch cannot issue document numbers.');
        }
        $policy = $this->policy($clinicId, $branchId, $type);
        $moment = Carbon::instance($at)->setTimezone($branch->time_zone ?: 'UTC');
        $period = $policy->reset_period->value === 'yearly' ? (string) $moment->year : 'ALL';
        $value = $this->advance($policy, $period, $actor);

        return $policy->format($value, $moment->year);
    }

    /** The branch's own active policy for the type, else the clinic-wide active one. */
    private function policy(int $clinicId, int $branchId, DocumentType $type): DocumentNumberingPolicy
    {
        $policy = DocumentNumberingPolicy::query()->where('clinic_id', $clinicId)->where('document_type', $type->value)->where('is_active', 1)
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branchId))
            ->orderByRaw('branch_id IS NULL')->first();
        if ($policy === null) {
            throw new DomainException('No active numbering policy exists for this document type.');
        }

        return $policy;
    }

    private function advance(DocumentNumberingPolicy $policy, string $period, ?User $actor): int
    {
        $connection = DB::connection();
        $capacity = min(10 ** $policy->number_width - 1, (int) self::LIMIT);
        $now = now()->utc()->format('Y-m-d H:i:s');
        $keys = [$policy->clinic_id, $policy->getKey(), $period];

        $next = $connection->selectOne(
            'UPDATE document_number_sequences SET current_value = current_value + 1, updated_at = ?
                WHERE clinic_id = ? AND numbering_policy_id = ? AND period_key = ? AND current_value < ? RETURNING current_value',
            [$now, ...$keys, $capacity],
            false,
        );
        if ($next !== null) {
            return (int) $next->current_value;
        }
        if ($connection->table('document_number_sequences')->where('clinic_id', $policy->clinic_id)
            ->where('numbering_policy_id', $policy->getKey())->where('period_key', $period)->exists()) {
            throw new OverflowException('The number sequence of this policy is exhausted for its width.');
        }

        $created = $connection->selectOne(
            'INSERT INTO document_number_sequences (clinic_id, numbering_policy_id, period_key, current_value, updated_at)
                SELECT ?, ?, ?, 1, ? WHERE NOT EXISTS (
                    SELECT 1 FROM document_number_sequences WHERE clinic_id = ? AND numbering_policy_id = ? AND period_key = ?
                ) RETURNING id',
            [...$keys, $now, ...$keys],
            false,
        );
        if ($created === null) {
            // Another writer created the counter between the two statements: take the next number from it.
            return $this->advance($policy, $period, $actor);
        }

        $event = $this->audit->record('document_number_sequence.created', 'document_number_sequence', (int) $created->id, $actor,
            source: $actor === null ? 'console' : 'web', clinicId: (int) $policy->clinic_id, scope: 'clinic');
        $this->audit->recordChanges($event, [
            'numbering_policy_id' => [null, (string) $policy->getKey()], 'period_key' => [null, $period],
        ]);

        return 1;
    }
}
