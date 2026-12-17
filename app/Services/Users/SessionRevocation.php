<?php

namespace App\Services\Users;

use App\Models\Users\User;
use Illuminate\Support\Facades\DB;

/**
 * P03.03 T04: ends an account's stored sessions. The application requires the database
 * session driver outside testing (see AppServiceProvider), so deleting the rows is enough.
 */
class SessionRevocation
{
    /** Delete the account's sessions, optionally keeping the one making the request. */
    public function purge(User $user, ?string $keep = null): void
    {
        if (config('session.driver') !== 'database') {
            return;
        }

        DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))
            ->where('user_id', $user->id)
            ->when($keep !== null, fn ($sessions) => $sessions->where('id', '<>', $keep))
            ->delete();
    }
}
