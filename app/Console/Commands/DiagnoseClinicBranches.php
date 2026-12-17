<?php

namespace App\Console\Commands;

use App\Models\Clinics\Clinic;
use Illuminate\Console\Command;

class DiagnoseClinicBranches extends Command
{
    protected $signature = 'clinics:diagnose-branches';

    protected $description = 'List existing clinics missing a branch or a designated main branch without changing data';

    public function handle(): int
    {
        $rows = Clinic::query()->whereDoesntHave('branches', fn ($query) => $query->where('is_main_branch', true))
            ->withCount('branches')->orderBy('id')->get()
            ->map(fn (Clinic $clinic): array => [
                $clinic->id, $clinic->code, $clinic->name, $clinic->status->value,
                $clinic->branches_count, $clinic->branches_count === 0 ? 'No branches' : 'No main branch',
            ]);

        $this->table(['ID', 'Code', 'Clinic', 'Status', 'Branches', 'Issue'], $rows);
        $this->info($rows->count().' affected clinic(s). No records changed.');

        return self::SUCCESS;
    }
}
