<?php

namespace App\Services\Tutorials;

use App\Models\Tutorials\TutorialProgress;
use App\Models\Tutorials\TutorialStep;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;

/** Personal platform checklist. Clinic management uses ClinicTutorialProgress. */
class TutorialProgressService
{
    public function __construct(private readonly TutorialGuide $guide, private readonly AuditTrail $audit) {}

    public function complete(User $user, string $stepCode): void
    {
        $this->setCompletion($user, $stepCode, true);
    }

    public function uncomplete(User $user, string $stepCode): void
    {
        $this->setCompletion($user, $stepCode, false);
    }

    private function setCompletion(User $user, string $code, bool $done): void
    {
        DB::transaction(function () use ($user, $code, $done): void {
            abort_unless($user->is_active && $user->scope === 'platform', 403);
            TutorialStep::where('step_code', $code)->lockForUpdate()->first();
            abort_unless($this->guide->offers($user, $code, app()->getLocale()), 404);
            $row = TutorialProgress::query()->whereNull('clinic_id')
                ->where('user_id', $user->id)->where('step_code', $code)->lockForUpdate()->first();
            if (($row?->completed_at !== null) === $done) {
                return;
            }

            $row ??= new TutorialProgress(['user_id' => $user->id, 'step_code' => $code]);
            $row->completed_at = $done ? now('UTC') : null;
            $row->saveOrFail();
            $this->audit->record($done ? 'tutorial_progress.completed' : 'tutorial_progress.cleared',
                'tutorial_progress', $row->id, $user);
        }, 3);
    }
}
