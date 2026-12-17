<?php

namespace App\Services\Tutorials;

use App\Models\Tutorials\TutorialProgress;
use App\Models\Users\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * P05.03 a user ticks or unticks their own tutorial steps. Platform users' progress has no
 * clinic; clinic users must wait for clinic membership (their clinic is not recorded yet).
 * Personal checklist state, so it is not audited.
 */
class TutorialProgressService
{
    public function __construct(private readonly TutorialGuide $guide) {}

    public function complete(User $user, string $stepCode): void
    {
        $this->assertCanTrack($user);
        abort_unless($this->guide->offers($user, $stepCode, app()->getLocale()), 404);

        try {
            DB::transaction(function () use ($user, $stepCode): void {
                $exists = TutorialProgress::query()
                    ->where('user_id', $user->getKey())->whereNull('clinic_id')->where('step_code', $stepCode)
                    ->lockForUpdate()->exists();

                if (! $exists) {
                    TutorialProgress::query()->create([
                        'clinic_id' => null,
                        'user_id' => $user->getKey(),
                        'step_code' => $stepCode,
                        'completed_at' => now(),
                    ]);
                }
            });
        } catch (UniqueConstraintViolationException) {
            // Marked done at the same moment in another request: already complete.
        }
    }

    public function uncomplete(User $user, string $stepCode): void
    {
        $this->assertCanTrack($user);

        TutorialProgress::query()
            ->where('user_id', $user->getKey())->whereNull('clinic_id')->where('step_code', $stepCode)
            ->delete();
    }

    private function assertCanTrack(User $user): void
    {
        // Clinic users' progress needs their clinic, which arrives with clinic membership.
        abort_unless($user->is_active && $user->scope === 'platform', 403);
    }
}
