<?php

namespace App\Http\Controllers\Clinic;

use App\Enums\NotificationDeliveryStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\NotificationDeliveryRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Policies\NotificationDeliveryPolicy;
use App\Services\Notifications\NotificationDeliveries;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class NotificationDeliveryController extends Controller
{
    public function __construct(private NotificationDeliveryPolicy $policy, private NotificationDeliveries $service) {}

    public function index(Request $request, Clinic $clinic, ClinicBranch $branch): Response|JsonResponse
    {
        $abilities = $this->policy->abilities($request->user(), $branch);
        abort_unless($abilities['view'] && (int) $branch->clinic_id === (int) $clinic->id, 403);
        $channels = config()->array('notification-templates.channels');
        $events = config()->array('notification-templates.events');
        $filters = $request->validate([
            'id' => 'nullable|integer|min:1', 'status' => ['nullable', Rule::enum(NotificationDeliveryStatus::class)],
            'channel' => ['nullable', 'string', Rule::in($channels)],
            'sort' => 'nullable|in:newest,oldest', 'page' => 'sometimes|integer|min:1|max:1000000',
        ]);
        $query = $this->service->visible($branch);
        foreach (['id', 'status', 'channel'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        $order = ($filters['sort'] ?? 'newest') === 'oldest' ? 'asc' : 'desc';
        $initial = $query->orderBy('attempted_at', $order)->orderBy('id', $order)->paginate(10, [
            'id', 'channel', 'status', 'recipient_masked', 'locale_code_snapshot', 'attempted_at', 'delivered_at', 'error_code',
        ]);
        if ($request->expectsJson() && ! $request->inertia()) {
            return response()->json($initial);
        }
        $path = route('clinic.notification-deliveries.index', [$clinic, $branch], false);
        $branchName = $branch->name;

        return Inertia::render('clinic/notification-deliveries/index', compact(
            'initial', 'filters', 'path', 'abilities', 'channels', 'events', 'branchName'
        ));
    }

    public function write(NotificationDeliveryRequest $request, Clinic $clinic, ClinicBranch $branch, ?int $delivery = null): JsonResponse
    {
        $id = $this->service->change($request->user(), $branch, $request->action(), $delivery, $request->validated());

        return response()->json(['id' => $id], $request->action() === 'queue' ? 201 : 200);
    }
}
