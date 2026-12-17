<?php

namespace App\Services\Users;

use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\Schema;

/**
 * Before-and-after values for an audited account change. Passwords and tokens are never
 * listed, and an email change is noted without either address.
 */
class UserChangeAudit
{
    private const FIELDS = [
        'username', 'name', 'locale_code', 'is_active',
        'preferred_calendar_code', 'preferred_numbering_system_code', 'preferred_time_zone',
    ];

    /** @return array<string, string|null> the stored values, to compare after saving */
    public static function snapshot(User $user): array
    {
        $values = [];
        foreach ([...self::FIELDS, 'email'] as $field) {
            $value = $user->exists ? $user->getRawOriginal($field) : null;
            $values[$field] = match ($value) {
                true => '1',
                false => '0',
                null => null,
                default => (string) $value,
            };
        }

        return $values;
    }

    /** @param array<string, string|null> $before */
    public static function record(string $logId, array $before, User $user): void
    {
        if (! Schema::hasTable('audit_log_changes')) {
            return;
        }

        $after = self::snapshot($user);
        $changes = [];
        foreach (self::FIELDS as $field) {
            $changes[$field] = [$before[$field], $after[$field]];
        }
        if ($before['email'] !== $after['email']) {
            $changes['email'] = [null, '[changed]'];
        }

        app(AuditTrail::class)->recordChanges($logId, $changes);
    }
}
