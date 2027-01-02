<?php

namespace App\Http\Controllers\Platform\Audit;

use App\Http\Controllers\Controller;
use App\Models\Audit\AuditLog;
use App\Services\Audit\AuditLogTimeline;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AuditLogController extends Controller
{
    public function index(Request $request, AuditLogTimeline $timeline): Response
    {
        $filters = $timeline->filters($request);

        Inertia::encryptHistory();

        return Inertia::render('platform/security/audit-logs/index',
            $timeline->page(AuditLog::query()->where('scope', 'platform'), $filters));
    }
}
