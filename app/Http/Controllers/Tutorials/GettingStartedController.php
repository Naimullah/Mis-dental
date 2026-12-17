<?php

namespace App\Http\Controllers\Tutorials;

use App\Http\Controllers\Controller;
use App\Models\Users\User;
use App\Services\Tutorials\TutorialGuide;
use App\Services\Tutorials\TutorialProgressService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** P05.02/P05.03 the signed-in user's onboarding steps and their own progress. */
class GettingStartedController extends Controller
{
    public function index(Request $request, TutorialGuide $guide): Response
    {
        $user = $this->user($request);

        return Inertia::render('getting-started', [
            'steps' => $guide->stepsFor($user, app()->getLocale()),
            // Progress is recorded for platform users now; clinic users need clinic membership first.
            'canTrack' => $user->is_active && $user->scope === 'platform',
        ]);
    }

    public function complete(Request $request, string $stepCode, TutorialProgressService $progress): RedirectResponse
    {
        $progress->complete($this->user($request), $stepCode);

        return back();
    }

    public function uncomplete(Request $request, string $stepCode, TutorialProgressService $progress): RedirectResponse
    {
        $progress->uncomplete($this->user($request), $stepCode);

        return back();
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
