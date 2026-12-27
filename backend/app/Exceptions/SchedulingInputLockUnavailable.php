<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * The scheduling-input lock backend could not provide a lock.
 *
 * This is deliberately distinct from Illuminate's LockTimeoutException:
 * a timeout means another request holds the lock and the caller should get a
 * 409, while this means the lock store itself is unreachable or unfit for
 * cross-process coordination and the caller should get a 503. Both refuse the
 * write, so neither can let a mutation proceed unprotected.
 */
final class SchedulingInputLockUnavailable extends RuntimeException
{
    public static function because(Throwable $previous): self
    {
        return new self(
            'The scheduling lock backend is unavailable, so the change was refused.',
            0,
            $previous,
        );
    }

    public static function forUnsharedStore(string $store, string $driver): self
    {
        return new self(sprintf(
            'The [%s] cache store (driver [%s]) cannot provide a cross-process scheduling lock. '
                .'Configure a shared store (database, redis, memcached or dynamodb).',
            $store,
            $driver,
        ));
    }
}