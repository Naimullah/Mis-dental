<?php

namespace App\Http\Controllers\Clinic\ClinicRooms;

use App\Http\Controllers\Controller;
use App\Http\Requests\ClinicRooms\ClinicRoomRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Services\Access\BranchMembershipAccess;
use App\Services\ClinicRooms\ClinicRoomService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class ClinicRoomController extends Controller
{
    public function __construct(
        private readonly ClinicRoomService $rooms,
        private readonly BranchMembershipAccess $access,
    ) {}

    /** JSON for API calls; the Inertia page for the browser. */
    public function index(Request $request, string $clinic, ClinicBranch $branch): JsonResponse|Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:180'],
            'status' => [Rule::in(['all', 'active', 'inactive', 'archived'])],
            'room_type' => ['nullable', Rule::in(config('clinic-rooms.room_types'))],
            'sort' => [Rule::in(['code', 'name', 'room_type'])],
            'dir' => [Rule::in(['asc', 'desc'])],
            'per_page' => ['integer', Rule::in([10, 25, 50, 100])],
            'page' => ['integer', 'min:1'],
        ]);
        $query = $this->rooms->visible($request->user(), $branch);
        $status = $filters['status'] ?? 'all';
        if ($status === 'archived') {
            $query->onlyTrashed();
        } elseif ($status !== 'all') {
            $query->where('is_active', $status === 'active');
        }
        if (($filters['room_type'] ?? null) !== null) {
            $query->where('room_type', $filters['room_type']);
        }
        $term = trim($filters['q'] ?? '');
        if ($term !== '') {
            $like = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(code LIKE ? ESCAPE '!' OR name LIKE ? ESCAPE '!')", [$like, $like]);
        }

        $page = $query->orderBy($filters['sort'] ?? 'code', $filters['dir'] ?? 'asc')->orderBy('id')
            ->paginate($filters['per_page'] ?? 25, ['id', 'code', 'name', 'room_type', 'is_active', 'deleted_at'])
            ->appends($filters);

        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($page)->header('Cache-Control', 'private, no-store');
        }

        $granted = $this->access->permissions($request->user(), $branch);

        return Inertia::render('clinic/rooms/index', [
            'branch' => ['id' => $branch->getKey(), 'name' => $branch->name],
            'rooms' => $page,
            'canTranslate' => in_array(Permission::VIEW_CLINIC_ROOM_TRANSLATIONS, $granted, true),
            'filters' => $filters,
            'roomTypes' => config('clinic-rooms.room_types'),
            'base' => route('clinic.rooms.index', [$branch->clinic_id, $branch->getKey()], false),
            'abilities' => [
                'create' => in_array(Permission::CREATE_CLINIC_ROOMS, $granted, true),
                'update' => in_array(Permission::UPDATE_CLINIC_ROOMS, $granted, true),
                'archive' => in_array(Permission::ARCHIVE_CLINIC_ROOMS, $granted, true),
                'restore' => in_array(Permission::RESTORE_CLINIC_ROOMS, $granted, true),
            ],
        ]);
    }

    public function store(ClinicRoomRequest $request, string $clinic, ClinicBranch $branch): RedirectResponse
    {
        $this->rooms->create($request->user(), $branch, $request->validated());

        return back(303);
    }

    public function update(ClinicRoomRequest $request, string $clinic, ClinicBranch $branch, int $room): RedirectResponse
    {
        $this->rooms->update($request->user(), $branch, $room, $request->validated());

        return back(303);
    }

    public function archive(Request $request, string $clinic, ClinicBranch $branch, int $room): RedirectResponse
    {
        $this->rooms->archive($request->user(), $branch, $room);

        return back(303);
    }

    public function restore(Request $request, string $clinic, ClinicBranch $branch, int $room): RedirectResponse
    {
        $this->rooms->restore($request->user(), $branch, $room);

        return back(303);
    }
}
