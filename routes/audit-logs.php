<?php

use App\Http\Controllers\Platform\Audit\AuditLogController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::get('/platform/security/audit-logs', [AuditLogController::class, 'index'])
    ->middleware(['auth', 'can:'.Permission::VIEW_AUDIT_LOGS, 'cache.headers:no_store'])
    ->name('platform.security.audit-logs.index');
