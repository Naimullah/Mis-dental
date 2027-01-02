<?php

use App\Http\Controllers\Clinic\Audit\AuditLogController as ClinicAuditLogController;
use App\Http\Controllers\Platform\Audit\AuditLogController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::get('/platform/security/audit-logs', [AuditLogController::class, 'index'])
    ->middleware(['auth', 'can:'.Permission::VIEW_AUDIT_LOGS, 'cache.headers:no_store'])
    ->name('platform.security.audit-logs.index');

// Read only. The permission belongs to clinic administrators.
Route::get('/clinic/{clinic}/audit-logs', [ClinicAuditLogController::class, 'index'])
    ->where('clinic', '[0-9]+')
    ->middleware(['auth', 'clinic.permission:'.Permission::VIEW_CLINIC_AUDIT_LOGS, 'cache.headers:private;no_store'])
    ->name('clinic.audit-logs.index');
