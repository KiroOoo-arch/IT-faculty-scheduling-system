<?php

namespace App\Services;

use App\Support\AiEngineTransportPolicy;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The one place the backend talks to the FastAPI AI engine.
 *
 * Centralising the call is what makes the shared secret reliable: every request
 * carries `Authorization: Bearer <AI_ENGINE_AUTH_TOKEN>`, and a future engine
 * call cannot forget it by building its own `Http` request. The token is read
 * from config/scheduling.php (which reads the environment); it is never
 * hardcoded, logged, or included in an exception message.
 *
 * The configured base URL is validated by App\Support\AiEngineTransportPolicy
 * before the request exists: a remote plaintext `http://` URL ΓÇö which would put
 * the bearer token on the wire in clear ΓÇö is refused, as is anything malformed.
 * Certificate verification is requested explicitly rather than inherited, so an
 * `https://` destination cannot be downgraded by a later client option.
 */
class AiEngineClient
{
    public static function post(string $path, array $payload = []): Response
    {
        return self::send($path, $payload, (int) config('scheduling.ai_engine.timeout'));
    }

    /**
     * The same authenticated call with an explicit timeout.
     *
     * A term-level batch runs one solve per section, sequentially, so the
     * single-section timeout would abort a perfectly healthy batch. The caller
     * passes a bounded value from config; nothing here removes the limit.
     */
    public static function postWithTimeout(string $path, array $payload, int $timeoutSeconds): Response
    {
        return self::send($path, $payload, $timeoutSeconds);
    }

    private static function send(string $path, array $payload, int $timeoutSeconds): Response
    {
        $token = trim((string) config('scheduling.ai_engine.token'));

        if ($token === '') {
            // Fail closed. Sending an unauthenticated request would be rejected
            // by the engine anyway, and silently continuing in development
            // would hide a deployment that forgot to set the shared secret.
            throw new RuntimeException('AI engine authentication is not configured.');
        }

        // Throws App\Exceptions\UnsafeAiEngineUrl before a request is built, so
        // no header is ever attached to an unapproved destination.
        $baseUrl = AiEngineTransportPolicy::resolve(
            (string) config('scheduling.ai_engine.url')
        );

        // Certificate and hostname verification are always enabled: either the
        // system CA trust store (`true`) or an explicit readable CA bundle file
        // mounted for internal HTTPS (`https://engine:8001`).
        $verifyOption = AiEngineTransportPolicy::resolveTlsVerifyOption(
            $baseUrl,
            config('scheduling.ai_engine.ca_bundle')
        );

        return Http::timeout($timeoutSeconds)
            ->withOptions(['verify' => $verifyOption])
            ->withToken($token)
            ->post($baseUrl . $path, $payload);
    }
}