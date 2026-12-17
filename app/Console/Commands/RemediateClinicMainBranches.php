<?php

namespace App\Console\Commands;

use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Clinics\MainBranchRemediation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Gate;

/**
 * Gives chosen clinics that have no branch the same draft main branch a new clinic gets.
 * Without --apply it only previews. Applying needs named clinics, a responsible user and a confirmation.
 */
class RemediateClinicMainBranches extends Command
{
    protected $signature = 'clinics:remediate-main-branches
        {--clinic=* : Clinic ids to remediate}
        {--actor= : Id of the platform user approving the change}
        {--apply : Write the changes}';

    protected $description = 'Preview or create the draft main branch of clinics that have no branch';

    public function handle(MainBranchRemediation $remediation): int
    {
        $ids = array_map('intval', (array) $this->option('clinic'));
        $eligible = $remediation->eligible($ids);
        $this->table(['ID', 'Code', 'Clinic'], $eligible->map(fn (Clinic $clinic): array => [$clinic->id, $clinic->code, $clinic->name]));

        if (! $this->option('apply')) {
            $this->info($eligible->count().' clinic(s) would receive a draft MAIN branch. No records changed.');

            return self::SUCCESS;
        }

        if ($ids === []) {
            $this->error('Name each approved clinic with --clinic=<id>.');

            return self::FAILURE;
        }
        $actor = User::query()->find((int) $this->option('actor'));
        if ($actor === null || ! Gate::forUser($actor)->allows(Permission::MANAGE_CLINICS) || $actor->scope !== 'platform' || ! $actor->is_active) {
            $this->error('Name an active platform user who may manage clinics with --actor=<id>.');

            return self::FAILURE;
        }
        if (! $this->confirm('Create '.$eligible->count().' draft main branch(es)?')) {
            $this->info('Cancelled. No records changed.');

            return self::SUCCESS;
        }

        $this->info($remediation->apply($actor, $ids).' draft main branch(es) created.');

        return self::SUCCESS;
    }
}
