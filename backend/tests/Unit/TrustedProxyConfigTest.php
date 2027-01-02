<?php

namespace Tests\Unit;

use App\Support\TrustedProxyConfig;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Unit coverage for fail-closed TRUSTED_PROXIES parsing.
 * Prepared in Milestone 2; execution deferred to Milestone 3.
 */
class TrustedProxyConfigTest extends TestCase
{
    #[Test]
    public function returns_null_when_unset_or_blank(): void
    {
        $this->assertNull(TrustedProxyConfig::parse(null));
        $this->assertNull(TrustedProxyConfig::parse(''));
        $this->assertNull(TrustedProxyConfig::parse('   '));
    }

    #[Test]
    public function parses_exact_proxy_ip_and_deduplicated_narrow_cidrs(): void
    {
        $this->assertSame(['172.30.10.2'], TrustedProxyConfig::parse('172.30.10.2'));
        $this->assertSame(
            ['172.30.10.2', '172.30.10.0/29', 'fd00::2/128'],
            TrustedProxyConfig::parse(' 172.30.10.2 , 172.30.10.0/29, 172.30.10.2, fd00::2/128 ')
        );
    }

    #[Test]
    public function rejects_wildcards_catch_alls_and_malformed_entries(): void
    {
        $invalid = [
            '*',
            '**',
            '0.0.0.0/0',
            '::/0',
            'REMOTE_ADDR',
            'remote_addr',
            '172.30.10.2, *',
            '172.30.10.2, ',
            'not-an-ip',
            '172.30.10.2/33',
            'fd00::1/129',
            '10.0.0.0/0',
            '172.30.10.2/24/8',
        ];

        foreach ($invalid as $value) {
            try {
                TrustedProxyConfig::parse($value);
                $this->fail("Expected TrustedProxyConfig::parse() to reject '{$value}'.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
