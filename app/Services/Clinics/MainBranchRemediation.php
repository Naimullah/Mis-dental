<?php

namespace App\Services\Clinics;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Backfill for clinics created before main branches were automatic. Only clinics with no branch
 * at all qualify: where branches exist, a person has to say which one is the main branch.
 * No address, legal entity or locale detail is invented.
 */
class MainBranchRemediation
{
    public function __construct(private readonly AuditTrail $audit) {}

    /**
     * @param  list<int>  $ids  all eligible clinics when empty
     * @return Collection<int, Clinic>
     */
    public function eligible(array $ids = []): Collection
    {
        return Clinic::query()->whereDoesntHave('branches')->where('status', '<>', ClinicStatus::Closed->value)
            ->when($ids !== [], fn ($query) => $query->whereKey($ids))->orderBy('id')->get();
    }

    /** @param list<int> $ids */
    public function apply(User $actor, array $ids): int
    {
        return DB::transaction(function () use ($actor, $ids): int {
            $created = 0;
            foreach (Clinic::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get() as $clinic) {
                // Checked again under the lock, so running twice or racing creates nothing extra.
                if ($clinic->status === ClinicStatus::Closed || $clinic->branches()->exists()) {
                    continue;
                }

                $branch = new ClinicBranch;
                $branch->clinic_id = $clinic->id;
                $branch->code = 'MAIN';
                $branch->name = $clinic->name;
                $branch->status = BranchStatus::Draft;
                $branch->is_main_branch = true;
                if (! $branch->save()) {
                    throw new RuntimeException('The main branch write was cancelled.');
                }
                $this->audit->record('branch.created', 'clinic_branch', $branch->id, $actor, source: 'console', clinicId: $clinic->id);
                $created++;
            }

            return $created;
        });
    }
}
