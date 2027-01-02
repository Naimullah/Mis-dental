<?php

namespace App\Http\Controllers\Platform\Tutorials;

use App\Http\Controllers\Controller;
use App\Http\Requests\TutorialProgressRequest;
use App\Models\Tutorials\TutorialStep;
use App\Policies\TutorialProgressPolicy;
use App\Services\Tutorials\ClinicTutorialProgress;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class TutorialProgressController extends Controller
{
    public function __construct(private ClinicTutorialProgress $service) {}

    public function index(Request $request, TutorialProgressPolicy $policy): Response
    {
        $actor = $request->user();
        $abilities = $policy->abilities($actor);
        $filters = $request->validate([
            'q' => 'nullable|string|max:100', 'status' => 'sometimes|in:all,completed,incomplete,archived',
            'sort' => 'sometimes|in:newest,step_code,completed_at', 'page' => 'sometimes|integer|min:1|max:100000',
        ]);
        $status = $filters['status'] ?? 'all';
        $query = $this->service->listing($actor, $status === 'archived')
            ->join('users as u', 'u.id', '=', 'tutorial_progress.user_id')
            ->select(['tutorial_progress.id', 'u.name', 'tutorial_progress.user_id', 'step_code', 'completed_at', 'tutorial_progress.deleted_at']);
        if ($status === 'completed') {
            $query->whereNotNull('completed_at');
        } elseif ($status === 'incomplete') {
            $query->whereNull('completed_at');
        }
        if (($filters['q'] ?? '') !== '') {
            $term = '%'.addcslashes($filters['q'], '\\%_').'%';
            $query->where(fn ($q) => $q->whereRaw("u.name LIKE ? ESCAPE '\\'", [$term])
                ->orWhereRaw("step_code LIKE ? ESCAPE '\\'", [$term]));
        }
        match ($filters['sort'] ?? 'newest') {
            'step_code' => $query->orderBy('step_code'),
            'completed_at' => $query->orderByDesc('completed_at'),
            default => null,
        };
        $rows = $query->orderByDesc('tutorial_progress.id')->paginate(15)->appends($filters);

        return Inertia::render('platform/tenants/tutorial-progress/index', [
            'abilities' => $abilities, 'filters' => $filters, 'rows' => $rows,
            'protectedCodes' => TutorialStep::PROTECTED_CODES,
            'clinicId' => $policy->authorize($actor, 'view'),
            ...($abilities['create'] ? $this->service->choices($actor) : ['members' => [], 'codes' => []]),
        ]);
    }

    public function store(TutorialProgressRequest $request): RedirectResponse
    {
        $this->service->create($request->user(), $request->integer('user_id'), (string) $request->validated('step_code'), $request->boolean('completed'));

        return to_route('platform.tenants.tutorial-progress.index');
    }

    public function update(TutorialProgressRequest $request, int $progress): RedirectResponse
    {
        $this->service->update($request->user(), $progress, $request->boolean('completed'));

        return back();
    }

    public function archive(TutorialProgressRequest $request, int $progress): RedirectResponse
    {
        $this->service->archive($request->user(), $progress);

        return back();
    }

    public function restore(TutorialProgressRequest $request, int $progress): RedirectResponse
    {
        $this->service->restore($request->user(), $progress);

        return back();
    }
}
