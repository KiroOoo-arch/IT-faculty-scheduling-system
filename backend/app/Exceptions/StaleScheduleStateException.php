<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The live timetable changed while the batch engine was planning it.
 *
 * Raised as the first operation inside the batch transaction, before any
 * schedule or session write, when the live-timetable fingerprint no longer
 * matches the one taken before the engine was called. Throwing is what makes
 * `DB::transaction()` roll the transaction back and rethrow; returning a value
 * (null included) would commit instead. `ScheduleController` catches it outside
 * the transaction and answers 409 with `persisted: false` and
 * `failure_category: stale_schedule_state`.
 *
 * The message names the condition only. It never carries the fingerprint or any
 * timetable content, so it is safe to log.
 */
class StaleScheduleStateException extends RuntimeException
{
}