<?php

namespace App\Http\Controllers\Announcements;

use App\Http\Controllers\Controller;
use App\Models\Users\User;
use App\Services\Announcements\AnnouncementFeed;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** P05.04 the signed-in clinic user's internal notices. */
class AnnouncementFeedController extends Controller
{
    public function __invoke(Request $request, AnnouncementFeed $feed): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->is_active && $user->scope === 'clinic', 403);
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:100']]) + ['q' => null];

        return Inertia::render('announcements', [
            'filters' => $filters,
            'announcements' => $feed->paginate($user, app()->getLocale(), $filters['q']),
        ]);
    }
}
