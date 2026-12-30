<?php

namespace Tests\Unit;

use App\Exceptions\DemoDatabaseTargetException;
use App\Support\DemoDatabaseTargetGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * DB-free unit tests for `DemoDatabaseTargetGuard`.
 *
 * Proves that every forbidden, default, cached, URL-overridden, or mismatched
 * target is rejected BEFORE any database probe/connection callback is invoked,
 * and that live identity/superuser mismatches fail closed.
 */
class DemoDatabaseTargetGuardTest extends TestCase
{
    /** @return array<string, mixed> */
    private function validContext(array $overrides = []): array
    {
        return array_merge([
            'expected_db' => 'itfss_track_a_demo',
            'expected_user' => 'itfss_track_a_runtime',
            'default_connection' => 'pgsql',
            'configured_db' => 'itfss_track_a_demo',
            'configured_user' => 'itfss_track_a_runtime',
            'configured_url' => '',
            'config_cached' => false,
            'env' => [
                'DB_URL' => '',
                'DATABASE_URL' => '',
            ],
            'require_expected_user' => true,
        ], $overrides);
    }

    /** @return array<string, array{0: string}> */
    public static function forbiddenDatabasesProvider(): array
    {
        return [
            'default development db' => ['scheduling_system'],
            'uppercase default db' => ['SCHEDULING_SYSTEM'],
            'disposable 20261019' => ['scheduling_system_test_disposable_20261019'],
            'disposable 20261017' => ['scheduling_system_test_disposable_20261017'],
            'disposable 20261018' => ['scheduling_system_test_disposable_20261018'],
            'integ05 test db' => ['it_faculty_sched_integ05_test'],
            'preserved MFA reference db' => ['itfss_demo_20261228'],
            'rehearsal db' => ['its_migration_rehearsal_20261014'],
            'laravel default' => ['laravel'],
            'postgres default' => ['postgres'],
        ];
    }

    #[Test]
    #[DataProvider('forbiddenDatabasesProvider')]
    public function it_refuses_forbidden_databases_before_opening_any_connection(string $forbiddenDb): void
    {
        $probeCalled = false;
        $probe = static function () use (&$probeCalled): array {
            $probeCalled = true;

            return ['db' => 'should_never_run', 'usr' => 'none', 'is_superuser' => false];
        };

        try {
            DemoDatabaseTargetGuard::verify(
                $this->validContext([
                    'expected_db' => $forbiddenDb,
                    'configured_db' => $forbiddenDb,
                ]),
                $probe
            );
            $this->fail("Expected forbidden database {$forbiddenDb} to be rejected.");
        } catch (DemoDatabaseTargetException) {
            $this->assertFalse($probeCalled, 'Live DB probe must never run for a forbidden database.');
        }
    }

    #[Test]
    public function it_refuses_cached_config_and_url_overrides_before_connecting(): void
    {
        $probeCalled = false;
        $probe = static function () use (&$probeCalled): array {
            $probeCalled = true;

            return ['db' => 'itfss_track_a_demo', 'usr' => 'itfss_track_a_runtime', 'is_superuser' => false];
        };

        $badContexts = [
            $this->validContext(['config_cached' => true]),
            $this->validContext(['configured_url' => 'postgresql://demo_user:placeholder@127.0.0.1:5432/other']),
            $this->validContext(['env' => ['DB_URL' => 'postgresql://demo_user:placeholder@127.0.0.1:5432/other', 'DATABASE_URL' => '']]),
            $this->validContext(['env' => ['DB_URL' => '', 'DATABASE_URL' => 'postgresql://demo_user:placeholder@127.0.0.1:5432/other']]),
            $this->validContext(['default_connection' => 'sqlite']),
            $this->validContext(['expected_db' => '']),
            $this->validContext(['configured_db' => 'other_db']),
            $this->validContext(['expected_user' => '', 'require_expected_user' => true]),
            $this->validContext(['configured_user' => 'postgres', 'expected_user' => 'postgres']),
            $this->validContext(['configured_user' => 'root', 'expected_user' => 'root']),
            $this->validContext(['configured_user' => 'wrong_role']),
        ];

        foreach ($badContexts as $index => $context) {
            try {
                DemoDatabaseTargetGuard::verify($context, $probe);
                $this->fail("Expected invalid context #{$index} to be refused.");
            } catch (DemoDatabaseTargetException $e) {
                $this->assertStringNotContainsString('postgresql://', $e->getMessage());
            }
        }

        $this->assertFalse($probeCalled, 'Live DB probe must never run when static checks fail.');
    }

    #[Test]
    public function it_refuses_live_database_role_and_superuser_mismatches(): void
    {
        $badLiveResponses = [
            ['db' => 'unexpected_db', 'usr' => 'itfss_track_a_runtime', 'is_superuser' => false],
            ['db' => 'itfss_track_a_demo', 'usr' => 'unexpected_role', 'is_superuser' => false],
            ['db' => 'itfss_track_a_demo', 'usr' => 'itfss_track_a_runtime', 'is_superuser' => true],
            ['db' => 'itfss_track_a_demo', 'usr' => 'itfss_track_a_runtime', 'is_superuser' => 't'],
            ['db' => 'itfss_track_a_demo', 'usr' => 'itfss_track_a_runtime', 'is_superuser' => null],
        ];

        foreach ($badLiveResponses as $index => $live) {
            try {
                DemoDatabaseTargetGuard::verify(
                    $this->validContext(),
                    static fn (): array => $live
                );
                $this->fail("Expected live mismatch #{$index} to fail closed.");
            } catch (DemoDatabaseTargetException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function it_passes_when_static_and_live_identity_match_for_non_superuser_role(): void
    {
        $result = DemoDatabaseTargetGuard::verify(
            $this->validContext(),
            static fn (): array => [
                'db' => 'itfss_track_a_demo',
                'usr' => 'itfss_track_a_runtime',
                'is_superuser' => false,
            ]
        );

        $this->assertSame([
            'database' => 'itfss_track_a_demo',
            'user' => 'itfss_track_a_runtime',
            'is_superuser' => false,
        ], $result);
    }

    #[Test]
    public function it_evaluates_demo_mode_flag_deterministically(): void
    {
        $this->assertFalse(DemoDatabaseTargetGuard::isDemoModeEnabled([]));
        $this->assertFalse(DemoDatabaseTargetGuard::isDemoModeEnabled(['ITFSS_DEMO_MODE' => 'false']));
        $this->assertFalse(DemoDatabaseTargetGuard::isDemoModeEnabled(['ITFSS_DEMO_MODE' => '0']));
        $this->assertTrue(DemoDatabaseTargetGuard::isDemoModeEnabled(['ITFSS_DEMO_MODE' => 'true']));
        $this->assertTrue(DemoDatabaseTargetGuard::isDemoModeEnabled(['ITFSS_DEMO_MODE' => '1']));
    }
}
