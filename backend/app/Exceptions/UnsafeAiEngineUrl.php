<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The configured AI engine URL cannot be used without exposing the bearer token.
 *
 * Raised by App\Support\AiEngineTransportPolicy before any request is built, so
 * the controller can answer with a fixed 502 instead of forwarding a URL,
 * credential or transport detail. The message is written to be safe to log: it
 * names the rule that failed, never the configured value.
 */
class UnsafeAiEngineUrl extends RuntimeException
{
}