<?php

namespace App\Services;

use Illuminate\Http\Client\Response;

/**
 * Reads a `Retry-After` value from an AI engine response, safely.
 *
 * The engine's rate limiter (H5) answers 429 with `Retry-After` in seconds.
 * Laravel reports the engine's 4xx as 422 with the engine's own message, and the
 * header used to be dropped on the way, so a caller could not tell how long to
 * wait. This class only decides whether the upstream value may be forwarded:
 *
 *   - only a 429 may carry one; another status is never given a header the
 *     engine did not send;
 *   - a missing or blank header is `null` ΓÇö no invented duration;
 *   - delay-seconds (`120`) is accepted as written;
 *   - an HTTP-date is accepted only when it parses;
 *   - anything else is `null`, so a malformed upstream value never reaches a
 *     client as a header a client library might choke on.
 *
 * No body, message or exception detail is read here, so nothing beyond the one
 * header value can leak through this path.
 */
final class AiEngineRetryAfter
{
    public static function header(Response $response): ?string
    {
        if ($response->status() !== 429) {
            return null;
        }

        $value = trim((string) $response->header('Retry-After'));

        if ($value === '') {
            return null;
        }

        // delay-seconds: the form the engine sends.
        if (ctype_digit($value)) {
            return $value;
        }

        // HTTP-date: only the RFC 7231 form, and only when it parses. A pattern
        // match comes first because strtotime() also accepts relative strings
        // ("-5", "tomorrow"), which are not a valid Retry-After value.
        $isHttpDate = preg_match(
            '/^(Mon|Tue|Wed|Thu|Fri|Sat|Sun), \d{2} (Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) \d{4} \d{2}:\d{2}:\d{2} GMT$/',
            $value,
        ) === 1;

        if (! $isHttpDate || strtotime($value) === false) {
            return null;
        }

        return $value;
    }
}