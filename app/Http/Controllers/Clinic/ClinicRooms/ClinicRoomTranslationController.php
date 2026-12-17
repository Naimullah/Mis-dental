<?php

namespace App\Http\Controllers\Clinic\ClinicRooms;

use App\Http\Requests\ClinicRooms\ClinicRoomTranslationRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Services\Access\BranchMembershipAccess;
use App\Services\ClinicRooms\ClinicRoomTranslationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class ClinicRoomTranslationController
{
    public function __construct(private ClinicRoomTranslationService $translations) {}

    public function edit(Request $request, string $clinic, ClinicBranch $branch, int $room, BranchMembershipAccess $access): Response
    {
        $locale = app()->getLocale();
        $props = $this->translations->editor($request->user(), $branch, $room, $locale);

        return Inertia::render('clinic/rooms/edit', $props + [
            'language' => $locale,
            'base' => route('clinic.rooms.update', [$clinic, $branch, $room], false),
            'canEdit' => in_array(Permission::UPDATE_CLINIC_ROOMS, $access->permissions($request->user(), $branch), true),
        ]);
    }

    public function change(ClinicRoomTranslationRequest $request, string $clinic, ClinicBranch $branch, int $room): RedirectResponse
    {
        $this->translations->change($request->user(), $branch, $room, $request->action(), $request->validated());

        return back(303);
    }
}
