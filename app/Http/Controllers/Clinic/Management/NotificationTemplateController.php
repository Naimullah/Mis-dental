<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Http\Controllers\Controller;
use App\Http\Requests\NotificationTemplateRequest;
use App\Models\Clinics\Clinic;
use App\Models\Notifications\NotificationTemplate;
use App\Policies\NotificationTemplatePolicy;
use App\Services\Notifications\NotificationTemplates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class NotificationTemplateController extends Controller
{
    public function __construct(private NotificationTemplates $service, private NotificationTemplatePolicy $policy) {}

    public function index(Request $request, Clinic $clinic): Response|JsonResponse
    {
        $abilities = $this->policy->abilities($request->user(), $clinic);
        abort_unless($abilities['view'], 403);
        $channels = config()->array('notification-templates.channels');
        $events = config()->array('notification-templates.events');
        $filters = $request->validate([
            'q' => 'nullable|string|max:160', 'status' => 'nullable|in:current,active,inactive,archived',
            'channel' => ['nullable', 'string', Rule::in($channels)],
            'sort' => 'nullable|in:event,subject,newest', 'page' => 'sometimes|integer|min:1|max:1000000',
        ]);
        $query = NotificationTemplate::where('clinic_id', $clinic->id);
        $status = $filters['status'] ?? 'current';
        if ($status === 'archived') {
            $query->onlyTrashed();
        } elseif ($status !== 'current') {
            $query->where('is_active', $status === 'active');
        }
        if ($filters['channel'] ?? null) {
            $query->where('channel', $filters['channel']);
        }
        if (($filters['q'] ?? '') !== '') {
            $query->whereRaw("instr(lower(event_code || ' ' || channel || ' ' || locale_code || ' ' || subject), lower(?)) > 0", [$filters['q']]);
        }
        $sort = $filters['sort'] ?? 'event';
        $query = match ($sort) {
            'newest' => $query->orderByDesc('id'),
            'subject' => $query->orderBy('subject'),
            default => $query->orderBy('event_code')->orderBy('channel')->orderBy('locale_code'),
        };
        $initial = $query->orderBy('id')->paginate(10, ['id','event_code','channel','locale_code','subject','body_template','is_active','deleted_at']);
        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($initial);
        }
        $path = route('clinic.notification-templates.index', [$clinic], false);
        $locales = $this->service->locales($clinic)->orderBy('l.code')->get(['l.code', 'l.native_name', 'l.english_name']);

        return Inertia::render('clinic/notification-templates/index', compact('abilities','initial','filters','path','channels','events','locales'));
    }

    public function write(NotificationTemplateRequest $request, Clinic $clinic, ?int $template = null): JsonResponse
    {
        $id = $this->service->change($request->user(), $clinic, $request->action(), $template, $request->validated());

        return response()->json(['id' => $id], $request->action() === 'create' ? 201 : 200);
    }
}
