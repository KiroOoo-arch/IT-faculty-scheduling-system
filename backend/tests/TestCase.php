<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use PDO;

abstract class TestCase extends BaseTestCase
{
    /**
     * Verify Laravel's actual runtime PDO connection(s) against the bootstrap's
     * approved PostgreSQL target BEFORE RefreshDatabase, DatabaseMigrations,
     * DatabaseTruncation, or DatabaseTransactions can run.
     *
     * Signature matches installed Laravel 13.29.0
     * Illuminate\Foundation\Testing\Concerns\InteractsWithTestCaseLifecycle::setUpTraits()
     * (protected, no native return type, returns the traits array).
     *
     * @return array
     */
    protected function setUpTraits()
    {
        if (class_exists(\DatabaseTargetGuard::class, false) && \DatabaseTargetGuard::hasVerifiedTarget()) {
            $database = $this->app->make('db');
            $defaultName = (string) $this->app['config']->get('database.default');

            $names = [$defaultName];

            $configuredConnections = [];
            if (method_exists($this, 'connectionsToTransact')) {
                $configuredConnections = $this->connectionsToTransact();
            } elseif (property_exists($this, 'connectionsToTransact') && is_array($this->connectionsToTransact)) {
                $configuredConnections = $this->connectionsToTransact;
            }

            if (is_array($configuredConnections)) {
                foreach ($configuredConnections as $connName) {
                    $resolved = $connName === null || $connName === '' ? $defaultName : (string) $connName;
                    if (! in_array($resolved, $names, true)) {
                        $names[] = $resolved;
                    }
                }
            }

            $entries = [];
            foreach ($names as $name) {
                $connection = $database->connection($name);
                $driver = (string) $connection->getDriverName();
                $writePdo = $connection->getPdo();

                if (! $writePdo instanceof PDO) {
                    throw new \RuntimeException(sprintf('DatabaseTargetGuard: connection "%s" did not return a PDO write handle.', $name));
                }

                $entries[] = [
                    'name'   => $name,
                    'driver' => $driver,
                    'pdo'    => $writePdo,
                ];

                if (method_exists($connection, 'getReadPdo')) {
                    $readPdo = $connection->getReadPdo();

                    if (! $readPdo instanceof PDO) {
                        throw new \RuntimeException(sprintf('DatabaseTargetGuard: connection "%s" did not return a PDO read handle.', $name));
                    }

                    if ($readPdo !== $writePdo) {
                        $entries[] = [
                            'name'   => $name.':read',
                            'driver' => $driver,
                            'pdo'    => $readPdo,
                        ];
                    }
                }
            }

            \DatabaseTargetGuard::assertRuntimeConnectionsMatch(
                $entries,
                static function (object $pdo): array {
                    if (! $pdo instanceof PDO) {
                        throw new \RuntimeException('Expected PDO runtime connection.');
                    }

                    $stmt = $pdo->query(\DatabaseTargetGuard::FULL_IDENTITY_SQL);
                    $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;

                    return is_array($row) ? $row : [];
                }
            );
        } else {
            // Fail closed when PostgreSQL is configured or active without a
            // guarded bootstrap (e.g. --no-configuration or --bootstrap vendor/autoload.php).
            // SQLite suites remain completely unaffected.
            $defaultName = (string) $this->app['config']->get('database.default', '');
            $namesToCheck = $defaultName !== '' ? [$defaultName] : [];

            $configuredConnections = [];
            if (method_exists($this, 'connectionsToTransact')) {
                $configuredConnections = $this->connectionsToTransact();
            } elseif (property_exists($this, 'connectionsToTransact') && is_array($this->connectionsToTransact)) {
                $configuredConnections = $this->connectionsToTransact;
            }

            if (is_array($configuredConnections)) {
                foreach ($configuredConnections as $connName) {
                    $resolved = ($connName === null || $connName === '') ? $defaultName : (string) $connName;
                    if ($resolved !== '' && ! in_array($resolved, $namesToCheck, true)) {
                        $namesToCheck[] = $resolved;
                    }
                }
            }

            foreach ($namesToCheck as $connName) {
                $configuredDriver = strtolower(trim((string) $this->app['config']->get("database.connections.{$connName}.driver", '')));
                if ($configuredDriver === 'pgsql' || strtolower(trim($connName)) === 'pgsql') {
                    throw new \RuntimeException(
                        sprintf(
                            'DatabaseTargetGuard: PostgreSQL test execution on connection "%s" requires a guarded PostgreSQL bootstrap with a verified target identity. Refusing fail-closed before traits or migrations can run.',
                            $connName
                        )
                    );
                }
            }

            if (method_exists($this->app, 'resolved') && $this->app->resolved('db')) {
                $database = $this->app->make('db');
                if (is_object($database) && method_exists($database, 'getConnections')) {
                    foreach ($database->getConnections() as $openName => $openConn) {
                        $driverName = is_object($openConn) && method_exists($openConn, 'getDriverName')
                            ? strtolower(trim((string) $openConn->getDriverName()))
                            : '';
                        $livePdoDriver = '';
                        if (is_object($openConn) && method_exists($openConn, 'getRawPdo')) {
                            $rawPdo = $openConn->getRawPdo();
                            if ($rawPdo instanceof PDO) {
                                try {
                                    $attr = $rawPdo->getAttribute(PDO::ATTR_DRIVER_NAME);
                                    $livePdoDriver = is_string($attr) ? strtolower(trim($attr)) : '';
                                } catch (\Throwable) {
                                    throw new \RuntimeException(
                                        sprintf(
                                            'DatabaseTargetGuard: could not inspect live PDO driver on connection "%s" without a verified target identity; refusing fail-closed.',
                                            (string) $openName
                                        )
                                    );
                                }
                            }
                        }

                        if ($driverName === 'pgsql' || $livePdoDriver === 'pgsql') {
                            throw new \RuntimeException(
                                sprintf(
                                    'DatabaseTargetGuard: active PostgreSQL connection "%s" detected without a verified target identity. Refusing fail-closed before traits or migrations can run.',
                                    (string) $openName
                                )
                            );
                        }
                    }
                }
            }
        }

        return parent::setUpTraits();
    }
}
