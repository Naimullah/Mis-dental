<?php

namespace App\Http\Controllers\Platform\Audit;

use App\Http\Controllers\Controller;
use App\Models\Audit\AuditLog;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class AuditLogController extends Controller
{
    public function index(Request $request, AuditTrail $trail): Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'action' => ['nullable', 'string', 'max:80', 'regex:/\A[a-z][a-z_.]+\z/'],
            'result' => ['nullable', Rule::in(['success', 'failure'])],
            'clinic_id' => ['nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('from') ? ['after_or_equal:from'] : [])],
            'sort' => ['nullable', Rule::in(['occurred_at', 'action', 'result'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);
        $sort = $filters['sort'] ?? 'occurred_at';
        $direction = ($filters['direction'] ?? '') === 'asc' ? 'asc' : 'desc';
        $platform = AuditLog::query()->where('scope', 'platform');
        $query = clone $platform;

        if (($filters['q'] ?? '') !== '') {
            $term = '%'.strtr($filters['q'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $actorId = filter_var($filters['q'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $query->where(function (Builder $matches) use ($term, $actorId): void {
                $matches->whereRaw("LOWER(action) LIKE LOWER(?) ESCAPE '!'", [$term])
                    ->orWhereRaw("LOWER(entity_type) LIKE LOWER(?) ESCAPE '!'", [$term])
                    ->orWhereRaw("LOWER(entity_id) LIKE LOWER(?) ESCAPE '!'", [$term]);
                if ($actorId !== false) {
                    $matches->orWhere('actor_id', $actorId);
                }
            });
        }

        foreach (['action', 'result', 'clinic_id'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (isset($filters['from'])) {
            $query->where('occurred_at', '>=', $filters['from'].' 00:00:00');
        }
        if (isset($filters['to'])) {
            $query->where('occurred_at', '<=', $filters['to'].' 23:59:59');
        }

        Inertia::encryptHistory();

        return Inertia::render('platform/security/audit-logs/index', [
            'filters' => [...$filters, 'sort' => $sort, 'direction' => $direction],
            'actions' => $platform->distinct()->orderBy('action')->pluck('action'),
            'logs' => $query->orderBy($sort, $direction)->orderByDesc('occurred_at')->orderByDesc('id')
                ->paginate(25)->appends($filters)->through(fn (AuditLog $log): array => [
                    ...$log->only(['id', 'actor_id', 'action', 'entity_type', 'entity_id', 'clinic_id', 'result', 'source']),
                    'occurred_at' => Date::parse($log->getRawOriginal('occurred_at'), 'UTC')->toIso8601String(),
                    'integrity_valid' => $trail->verify($log),
                ]),
        ]);
    }
}
