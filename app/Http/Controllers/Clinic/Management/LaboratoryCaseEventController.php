<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Enums\LaboratoryCaseStatus;
use App\Http\Controllers\Controller;
use App\Models\Branches\ClinicBranch;
use App\Models\Laboratory\LaboratoryCaseEvent;
use App\Policies\LaboratoryCaseEventPolicy;
use App\Services\Laboratory\LaboratoryCases;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Read-only timeline of one case. */
final class LaboratoryCaseEventController extends Controller
{
    public function __construct(private readonly LaboratoryCases $cases, private readonly LaboratoryCaseEventPolicy $policy) {}

    public function index(Request $request, string $clinic, ClinicBranch $branch, int $case): Response
    {
        $actor = $request->user();
        $this->policy->authorize($actor, $branch);
        $record = $this->cases->visible($actor, $branch)->findOrFail($case);
        $zone = $this->cases->zone($branch);
        $mayNotes = $this->policy->allows($actor, $branch, 'notes');
        $clinicId = (int) $branch->clinic_id;

        $data = $request->validate([
            'status' => ['nullable', Rule::in(['all', ...LaboratoryCaseStatus::values()])],
            'actor' => ['nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('from') ? ['after_or_equal:from'] : [])],
            'dir' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);
        $filters = ['status' => $data['status'] ?? 'all', 'actor' => (string) ($data['actor'] ?? ''), 'from' => $data['from'] ?? '',
            'to' => $data['to'] ?? '', 'dir' => $data['dir'] ?? 'desc'];

        $query = LaboratoryCaseEvent::query()->where('laboratory_case_events.clinic_id', $clinicId)
            ->where('laboratory_case_events.case_id', $record->id);
        if ($filters['status'] !== 'all') {
            $query->where('new_status', $filters['status']);
        }
        if ($filters['actor'] !== '') {
            $query->where('actor_user_id', (int) $filters['actor']);
        }
        // The dates are whole days of the branch.
        if ($filters['from'] !== '') {
            $query->where('occurred_at', '>=', Carbon::parse($filters['from'], $zone)->startOfDay()->utc()->format('Y-m-d H:i:s'));
        }
        if ($filters['to'] !== '') {
            $query->where('occurred_at', '<', Carbon::parse($filters['to'], $zone)->addDay()->startOfDay()->utc()->format('Y-m-d H:i:s'));
        }

        $actors = DB::table('users')->whereIn('id', LaboratoryCaseEvent::where(['clinic_id' => $clinicId, 'case_id' => $record->id])->select('actor_user_id'))
            ->orderBy('name')->orderBy('id')->get(['id', 'name']);
        $names = $actors->pluck('name', 'id');
        $page = $query->orderBy('occurred_at', $filters['dir'])->orderBy('id', $filters['dir'])->paginate(25)->appends($filters);
        $page->through(fn (LaboratoryCaseEvent $event): array => [
            'id' => $event->id, 'previous_status' => $event->previous_status?->value, 'new_status' => $event->new_status->value,
            'actor' => (string) $names->get($event->actor_user_id),
            'occurred_at' => $event->occurred_at->copy()->setTimezone($zone)->format('Y-m-d H:i'),
            ...($mayNotes ? ['note' => $event->note] : []),
        ]);

        return Inertia::render('clinic/laboratory-cases/history', [
            'branch' => ['id' => $branch->id, 'name' => $branch->name, 'time_zone' => $zone],
            'case' => ['id' => $record->id, 'case_no' => $record->case_no],
            'casesUrl' => route('clinic.laboratory-cases.index', [$clinicId, $branch->id], false),
            'base' => route('clinic.laboratory-case-events.index', [$clinicId, $branch->id, $record->id], false),
            'filters' => $filters,
            'events' => $page,
            'actors' => $actors,
        ]);
    }
}
