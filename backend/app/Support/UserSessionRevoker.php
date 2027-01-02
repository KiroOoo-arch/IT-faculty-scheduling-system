<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Revokes database-backed Laravel sessions belonging to a specific user.
 *
 * Transaction and connection semantics (F-3):
 * - When `session.connection` is null/empty (the default production setup),
 *   `DB::connection(null)` resolves the default application database connection
 *   and participates atomically in the caller's enclosing `DB::transaction()`.
 * - When `session.connection` is configured to a separate database connection,
 *   deletion executes on that connection and is NOT distributed-atomic with
 *   the MFA transaction on the primary connection. Callers invoke this helper
 *   inside the MFA transaction BEFORE committing account/token changes so
 *   ordering is fail-closed: any revocation failure aborts the MFA change, and
 *   if a later write fails after sessions were revoked on a separate
 *   connection, the safe side effect is that the user must sign in again.
 * - Exceptions are never swallowed so callers' transactions roll back on
 *   failure.
 * - When `session.driver` is not `database`, this helper is a safe no-op and
 *   issues zero SQL queries against the session table. Server-side
 *   multi-device session revocation is not implemented for non-database
 *   session backends (`array`, `file`, `cookie`, `redis`).
 */
class UserSessionRevoker
{
    /**
     * Static entry point resolving through the container so tests can inject a
     * failing double while production calls remain concise.
     *
     * @param  int|string  $userId
     * @param  string|null  $exceptSessionId  Optional current session ID to preserve.
     * @return int Number of deleted session rows (0 when driver is not `database`).
     */
    public static function revokeForUser(int|string $userId, ?string $exceptSessionId = null): int
    {
        return app(self::class)->revoke($userId, $exceptSessionId);
    }

    /**
     * Delete database-backed sessions owned by the given user ID.
     *
     * @param  int|string  $userId
     * @param  string|null  $exceptSessionId  Optional current session ID to preserve.
     * @return int Number of deleted session rows (0 when driver is not `database`).
     */
    public function revoke(int|string $userId, ?string $exceptSessionId = null): int
    {
        $driver = strtolower(trim((string) config('session.driver', '')));

        if ($driver !== 'database') {
            return 0;
        }

        $connection = config('session.connection');
        $resolvedConnection = is_string($connection) && trim($connection) !== ''
            ? trim($connection)
            : null;

        $table = trim((string) config('session.table', 'sessions'));
        if ($table === '') {
            $table = 'sessions';
        }

        $query = DB::connection($resolvedConnection)
            ->table($table)
            ->where('user_id', $userId);

        if ($exceptSessionId !== null && $exceptSessionId !== '') {
            $query->where('id', '!=', $exceptSessionId);
        }

        return $query->delete();
    }
}
