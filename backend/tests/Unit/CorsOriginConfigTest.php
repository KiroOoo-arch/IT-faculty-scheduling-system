<?php

namespace Tests\Unit;

use App\Support\CorsOriginConfig;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Unit coverage for environment-aware CORS origin restriction.
 * Prepared in Milestone 2; execution deferred to Milestone 3.
 */
class CorsOriginConfigTest extends TestCase
{
    #[Test]
    public function production_allows_only_configured_https_origin_without_dev_origins(): void
    {
        $this->assertSame(
            ['https://scheduling.example.edu'],
            CorsOriginConfig::resolve('https://scheduling.example.edu/', 'production')
        );
    }

    #[Test]
    public function production_fails_closed_for_missing_wildcard_http_or_loopback_origins(): void
    {
        $rejected = [
            null,
            '',
            '*',
            'https://*.example.edu',
            'http://scheduling.example.edu',
            'https://localhost:5173',
            'https://127.0.0.1:5173',
            'https://[::1]:5173',
            'https://scheduling.example.edu/app',
            'https://user:pass@scheduling.example.edu',
        ];

        foreach ($rejected as $origin) {
            $this->assertSame([], CorsOriginConfig::resolve($origin, 'production'));
        }
    }

    #[Test]
    public function non_production_preserves_configured_and_local_dev_origins(): void
    {
        $this->assertSame(
            ['http://127.0.0.1:5173', 'http://localhost:5173', 'http://localhost:3000'],
            CorsOriginConfig::resolve('http://127.0.0.1:5173', 'e2e')
        );

        $this->assertSame(
            ['http://localhost:5173', 'http://127.0.0.1:5173', 'http://localhost:3000'],
            CorsOriginConfig::resolve(null, 'local')
        );
    }
}
