<?php

namespace App\Services\Roles;

use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class RoleWriteAudit
{
    public function __construct(private readonly AuditTrail $trail) {}

    public function refused(User $actor, ?int $roleId, string $reason, ?int $clinicId = null): void
    {
        DB::transaction(function () use ($actor, $roleId, $reason, $clinicId): void {
            $id = $this->trail->record('role.write_refused', 'role', $roleId, $actor, 'failure', clinicId: $clinicId);
            if (Schema::hasTable('audit_log_changes')) {
                $this->trail->recordChanges($id, ['reason' => [null, $reason]]);
            }
        });
    }
}
