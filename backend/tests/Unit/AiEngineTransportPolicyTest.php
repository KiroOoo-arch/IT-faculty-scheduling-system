<?php

namespace Tests\Unit;

use App\Exceptions\UnsafeAiEngineUrl;
use App\Support\AiEngineTransportPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * SEC-P3-04: the Laravel → AI engine hop must never carry the bearer token to a
 * remote plaintext destination.
 *
 * These are pure policy tests: no HTTP request is built, no engine is contacted
 * and no credential exists in them.
 */
class AiEngineTransportPolicyTest extends TestCase
{
    public function test_the_default_loopback_http_url_is_accepted(): void
    {
        $this->assertSame(
            'http://127.0.0.1:8001',
            AiEngineTransportPolicy::resolve('http://127.0.0.1:8001')
        );
    }

    public function test_the_documented_default_constant_matches_the_shipped_configuration(): void
    {
        $this->assertSame('http://127.0.0.1:8001', AiEngineTransportPolicy::DEFAULT_URL);

        $config = file_get_contents(dirname(__DIR__, 2).'/config/scheduling.php');

        $this->assertIsString($config);
        $this->assertStringContainsString("'http://127.0.0.1:8001'", $config);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function acceptedUrls(): array
    {
        return [
            'loopback without port' => ['http://127.0.0.1', 'http://127.0.0.1'],
            'other loopback port' => ['http://127.0.0.1:9001', 'http://127.0.0.1:9001'],
            'wide loopback block' => ['http://127.5.0.9:8001', 'http://127.5.0.9:8001'],
            'localhost name' => ['http://localhost:8001', 'http://localhost:8001'],
            'ipv6 loopback' => ['http://[::1]:8001', 'http://[::1]:8001'],
            'https remote' => ['https://engine.internal', 'https://engine.internal'],
            'https remote with port and path' => [
                'https://engine.internal:8443/engine/',
                'https://engine.internal:8443/engine',
            ],
            'uppercase scheme and host' => ['HTTP://127.0.0.1:8001', 'http://127.0.0.1:8001'],
            'trailing slash' => ['http://127.0.0.1:8001/', 'http://127.0.0.1:8001'],
            'surrounding whitespace' => ["  http://127.0.0.1:8001\n", 'http://127.0.0.1:8001'],
        ];
    }

    #[DataProvider('acceptedUrls')]
    public function test_permitted_destinations_are_normalised(string $configured, string $expected): void
    {
        $this->assertSame($expected, AiEngineTransportPolicy::resolve($configured));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function rejectedUrls(): array
    {
        return [
            'remote plaintext hostname' => ['http://engine:8001'],
            'remote plaintext fqdn' => ['http://engine.internal:8001'],
            'remote plaintext private ip' => ['http://192.168.1.20:8001'],
            'remote plaintext public ip' => ['http://203.0.113.10:8001'],
            'scheme relative' => ['//engine.internal:8001'],
            'no scheme' => ['engine.internal:8001'],
            'invalid string' => ['not a url at all'],
            'missing host' => ['http://'],
            'empty host with path' => ['http:///generate'],
            'unsupported scheme ftp' => ['ftp://127.0.0.1:8001'],
            'unsupported scheme file' => ['file:///etc/passwd'],
            'unsupported scheme gopher' => ['gopher://127.0.0.1:8001'],
            'embedded credentials' => ['http://user:pass@127.0.0.1:8001'],
            'embedded empty password' => ['https://user@engine.internal'],
            'lookalike userinfo' => ['http://127.0.0.1:8001@engine.internal'],
            'port zero' => ['http://127.0.0.1:0'],
            'port above range' => ['http://127.0.0.1:70000'],
            'non numeric port' => ['http://127.0.0.1:abc'],
            'query string' => ['http://127.0.0.1:8001?target=elsewhere'],
            'fragment' => ['http://127.0.0.1:8001#frag'],
            'dot segment' => ['http://127.0.0.1:8001/../admin'],
            'encoded dot segment' => ['http://127.0.0.1:8001/%2e%2e/admin'],
            'trailing dot host' => ['http://127.0.0.1.:8001'],
            'internal whitespace' => ['http://127.0.0.1 :8001'],
            'backslash' => ['http:\\127.0.0.1:8001'],
            'empty string' => [''],
            'blank string' => ['   '],
        ];
    }

    #[DataProvider('rejectedUrls')]
    public function test_untrusted_destinations_are_refused(string $configured): void
    {
        $this->expectException(UnsafeAiEngineUrl::class);

        AiEngineTransportPolicy::resolve($configured);
    }

    public function test_refusal_messages_do_not_repeat_the_configured_value(): void
    {
        foreach ([
            'http://engine.internal:8001',
            'http://user:token-value@127.0.0.1:8001',
            'https://engine.internal/../admin',
        ] as $configured) {
            try {
                AiEngineTransportPolicy::resolve($configured);
                $this->fail('An unsafe AI engine URL must be refused.');
            } catch (UnsafeAiEngineUrl $e) {
                $message = $e->getMessage();

                $this->assertStringNotContainsString('engine.internal', $message);
                $this->assertStringNotContainsString('token-value', $message);
                $this->assertStringNotContainsString('8001', $message);
            }
        }
    }

    public function test_container_service_name_engine_requires_https_and_rejects_http(): void
    {
        $this->assertSame(
            'https://engine:8001',
            AiEngineTransportPolicy::resolve('https://engine:8001')
        );

        $this->expectException(UnsafeAiEngineUrl::class);
        AiEngineTransportPolicy::resolve('http://engine:8001');
    }

    public function test_tls_verify_option_defaults_to_true_when_ca_bundle_unset(): void
    {
        $this->assertTrue(AiEngineTransportPolicy::resolveTlsVerifyOption('https://engine:8001', null));
        $this->assertTrue(AiEngineTransportPolicy::resolveTlsVerifyOption('https://engine:8001', ''));
        $this->assertTrue(AiEngineTransportPolicy::resolveTlsVerifyOption('https://engine:8001', '   '));
    }

    public function test_tls_verify_option_accepts_existing_readable_ca_bundle_file(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'itfss_ca_');
        $this->assertIsString($tmpFile);
        file_put_contents($tmpFile, "-----BEGIN CERTIFICATE-----\ntest\n-----END CERTIFICATE-----\n");

        try {
            $this->assertSame(
                $tmpFile,
                AiEngineTransportPolicy::resolveTlsVerifyOption('https://engine:8001', $tmpFile)
            );
        } finally {
            @unlink($tmpFile);
        }
    }

    public function test_tls_verify_option_fails_closed_for_missing_or_directory_ca_bundle(): void
    {
        foreach ([
            sys_get_temp_dir().'/itfss_nonexistent_ca_bundle_20261227.crt',
            sys_get_temp_dir(),
            "/tmp/ca.crt\nforged",
        ] as $badPath) {
            try {
                AiEngineTransportPolicy::resolveTlsVerifyOption('https://engine:8001', $badPath);
                $this->fail("Invalid CA bundle path must fail closed: {$badPath}");
            } catch (UnsafeAiEngineUrl $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }
}
