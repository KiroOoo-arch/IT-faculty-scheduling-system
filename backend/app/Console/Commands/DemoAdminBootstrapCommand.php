<?php

namespace App\Console\Commands;

use App\Exceptions\DemoDatabaseTargetException;
use App\Models\User;
use App\Support\AdminBootstrapConfig;
use App\Support\DemoDatabaseTargetGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Standalone, idempotent administrator bootstrap for a fresh Track A demo DB.
 *
 * Unlike `DatabaseSeeder`, this command creates ONLY the initial administrator
 * user record and NEVER seeds legacy starter rooms, sections (`BSIT 1A`),
 * subjects, or faculty. It refuses forbidden/default database targets, refuses
 * superuser runtime roles, never accepts a password via CLI arguments, never
 * logs or echoes credentials, and refuses to overwrite any existing unrelated
 * administrator or non-admin account.
 */
class DemoAdminBootstrapCommand extends Command
{
    protected $signature = 'demo:bootstrap-admin
        {--expected-db= : Required explicit target demo database name (verified against live PostgreSQL)}
        {--expected-user= : Optional explicit expected database runtime role}
        {--email= : Optional administrator email (defaults to ADMIN_INITIAL_EMAIL or admin@example.com)}
        {--name=Demo Admin : Optional administrator display name}';

    protected $description = 'Safely create the single initial demo administrator account on an explicitly verified dedicated database without running DatabaseSeeder.';

    /** @var callable|null */
    private $guardVerifier;

    public function __construct(?callable $guardVerifier = null)
    {
        parent::__construct();
        $this->guardVerifier = $guardVerifier;
    }

    public function handle(): int
    {
        $expectedDb = trim((string) $this->option('expected-db'));
        $expectedUserOption = $this->option('expected-user');
        $expectedUser = is_string($expectedUserOption) && trim($expectedUserOption) !== ''
            ? trim($expectedUserOption)
            : null;

        if ($expectedDb === '') {
            $this->error('Missing required --expected-db=<database> option.');

            return self::FAILURE;
        }

        try {
            $identity = $this->verifyDatabaseTarget($expectedDb, $expectedUser);
        } catch (DemoDatabaseTargetException $e) {
            $this->error('Database safety gate refused bootstrap: '.$e->getMessage());

            return self::FAILURE;
        }

        try {
            $emailOption = $this->option('email');
            $rawEmail = is_string($emailOption) && trim($emailOption) !== ''
                ? trim($emailOption)
                : $this->readProcessEnv('ADMIN_INITIAL_EMAIL');
            $email = AdminBootstrapConfig::resolveInitialEmail($rawEmail);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $nameOption = trim((string) $this->option('name'));
        $name = $nameOption !== '' ? $nameOption : 'Demo Admin';

        // Pre-check existing account state before requesting any password.
        $preCheck = $this->inspectExistingAccounts($email);
        if ($preCheck['state'] === 'idempotent_existing') {
            $existing = $preCheck['user'];
            $this->info(sprintf(
                'Database verified (%s as %s). Sole administrator already exists (id=%d, email=%s, role=%s); no changes made.',
                $identity['database'],
                $identity['user'],
                $existing->id,
                $existing->email,
                $existing->role
            ));

            return self::SUCCESS;
        }

        if ($preCheck['state'] === 'refuse') {
            $this->error($preCheck['reason']);

            return self::FAILURE;
        }

        $rawPassword = null;
        $confirmation = null;

        try {
            $rawPassword = $this->resolvePasswordInput();
            if ($rawPassword === null) {
                return self::FAILURE;
            }

            // Always apply full non-testing AdminBootstrapConfig strength rules
            // (minimum 12 characters, non-empty, non-forbidden) for demo admin bootstrap.
            $validatedPassword = AdminBootstrapConfig::resolveInitialPassword(
                $rawPassword,
                'local'
            );

            $passwordHash = Hash::make($validatedPassword);
            $validatedPassword = null;
            $rawPassword = null;

            $outcome = DB::transaction(function () use ($email, $name, $passwordHash): array {
                $state = $this->inspectExistingAccounts($email);

                if ($state['state'] === 'idempotent_existing') {
                    return $state;
                }

                if ($state['state'] === 'refuse') {
                    return $state;
                }

                $user = User::create([
                    'name' => $name,
                    'email' => $email,
                    'password' => $passwordHash,
                    'role' => 'admin',
                ]);

                return [
                    'state' => 'created',
                    'user' => $user,
                ];
            });
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            $rawPassword = null;
            $confirmation = null;
            $validatedPassword = null;
            $passwordHash = null;
        }

        if ($outcome['state'] === 'refuse') {
            $this->error($outcome['reason']);

            return self::FAILURE;
        }

        /** @var User $user */
        $user = $outcome['user'];
        $verb = $outcome['state'] === 'created' ? 'created' : 'already exists (unchanged)';

        $this->info(sprintf(
            'Database verified (%s as %s). Administrator %s: id=%d, email=%s, role=%s.',
            $identity['database'],
            $identity['user'],
            $verb,
            $user->id,
            $user->email,
            $user->role
        ));

        return self::SUCCESS;
    }

    /**
     * @return array{database: string, user: string, is_superuser: bool}
     */
    private function verifyDatabaseTarget(string $expectedDb, ?string $expectedUser): array
    {
        if ($this->guardVerifier !== null) {
            return ($this->guardVerifier)($expectedDb, $expectedUser);
        }

        return DemoDatabaseTargetGuard::verify(
            DemoDatabaseTargetGuard::contextFromRuntime(
                expectedDbOverride: $expectedDb,
                expectedUserOverride: $expectedUser,
                requireExpectedUser: false
            )
        );
    }

    /**
     * Enforce strict single-administrator non-overwrite rules.
     *
     * @return array{state: 'create'|'idempotent_existing'|'refuse', user?: User, reason?: string}
     */
    private function inspectExistingAccounts(string $email): array
    {
        $admins = User::where('role', 'admin')
            ->orderBy('id')
            ->get(['id', 'email', 'role']);

        $emailOwner = User::where('email', $email)
            ->first(['id', 'email', 'role']);

        if ($admins->count() > 1) {
            return [
                'state' => 'refuse',
                'reason' => sprintf(
                    'Refusing bootstrap: database already contains %d administrator accounts. No accounts were modified.',
                    $admins->count()
                ),
            ];
        }

        if ($emailOwner !== null && $emailOwner->role !== 'admin') {
            return [
                'state' => 'refuse',
                'reason' => sprintf(
                    'Refusing bootstrap: email %s belongs to an existing non-admin account (role=%s). No accounts were modified.',
                    $email,
                    $emailOwner->role
                ),
            ];
        }

        if ($admins->count() === 1) {
            /** @var User $soleAdmin */
            $soleAdmin = $admins->first();

            if ($emailOwner !== null && (int) $soleAdmin->id === (int) $emailOwner->id) {
                return [
                    'state' => 'idempotent_existing',
                    'user' => $soleAdmin,
                ];
            }

            return [
                'state' => 'refuse',
                'reason' => sprintf(
                    'Refusing bootstrap: another administrator account (%s) already exists. No accounts were modified.',
                    $soleAdmin->email
                ),
            ];
        }

        return ['state' => 'create'];
    }

    private function resolvePasswordInput(): ?string
    {
        $fromEnv = $this->readProcessEnv('ADMIN_INITIAL_PASSWORD');
        if ($fromEnv !== null && trim($fromEnv) !== '') {
            return $fromEnv;
        }

        if (! $this->input->isInteractive()) {
            $this->error(
                'ADMIN_INITIAL_PASSWORD must be provided via protected process environment variable when running non-interactively.'
            );

            return null;
        }

        $entered = $this->secret('Enter initial administrator password (minimum 12 characters)');
        $confirm = $this->secret('Confirm initial administrator password');

        if (! is_string($entered) || ! is_string($confirm) || $entered !== $confirm) {
            $this->error('Administrator password confirmation did not match. No account was created.');

            return null;
        }

        return $entered;
    }

    private function readProcessEnv(string $key): ?string
    {
        foreach ([$_ENV, $_SERVER] as $bag) {
            if (array_key_exists($key, $bag) && $bag[$key] !== null && (string) $bag[$key] !== '') {
                return (string) $bag[$key];
            }
        }

        $value = getenv($key);

        if ($value !== false && $value !== '') {
            return (string) $value;
        }

        return null;
    }
}
