<?php

namespace Tests\Feature;

use App\Console\Commands\DemoAdminBootstrapCommand;
use App\Models\Faculty;
use App\Models\Room;
use App\Models\Section;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernelContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Tests\TestCase;

/**
 * Isolated SQLite feature tests for `php artisan demo:bootstrap-admin`.
 *
 * Covers:
 * - Real fail-closed rejection of forbidden/missing DB targets before DB writes.
 * - Fresh creation of ONLY the single admin account (zero legacy DatabaseSeeder rows).
 * - Interactive hidden password prompt + confirmation and process env password handling.
 * - Minimum password strength enforcement and zero secret echoing.
 * - Idempotent no-op when the requested email is already the sole administrator.
 * - Fail-closed refusal when another admin exists, multiple admins exist, or a
 *   non-admin account holds the requested email.
 */
class DemoAdminBootstrapCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        unset($_ENV['ADMIN_INITIAL_PASSWORD'], $_SERVER['ADMIN_INITIAL_PASSWORD']);
        putenv('ADMIN_INITIAL_PASSWORD');
        unset($_ENV['ADMIN_INITIAL_EMAIL'], $_SERVER['ADMIN_INITIAL_EMAIL']);
        putenv('ADMIN_INITIAL_EMAIL');
        parent::tearDown();
    }

    private function registerCommandWithStubGuard(string $expectedDb = 'itfss_track_a_demo', string $expectedUser = 'itfss_track_a_runtime'): void
    {
        $command = new DemoAdminBootstrapCommand(
            static fn (string $db, ?string $user): array => [
                'database' => $db !== '' ? $db : $expectedDb,
                'user' => $user ?? $expectedUser,
                'is_superuser' => false,
            ]
        );

        $this->app->make(ConsoleKernelContract::class)->registerCommand($command);
    }

    #[Test]
    public function it_refuses_missing_or_forbidden_database_targets_using_real_guard(): void
    {
        $this->artisan('demo:bootstrap-admin')
            ->assertExitCode(1);

        $this->artisan('demo:bootstrap-admin', ['--expected-db' => 'scheduling_system'])
            ->assertExitCode(1);

        $this->artisan('demo:bootstrap-admin', ['--expected-db' => 'itfss_demo_20261228'])
            ->assertExitCode(1);

        $this->assertSame(0, User::count());
    }

    #[Test]
    public function it_creates_only_the_administrator_via_env_password_without_seeding_legacy_data(): void
    {
        $this->registerCommandWithStubGuard();

        $strongSecret = 'TrackADemo#2026UniqueSecret!';
        $_ENV['ADMIN_INITIAL_PASSWORD'] = $strongSecret;
        putenv("ADMIN_INITIAL_PASSWORD={$strongSecret}");

        $exitCode = Artisan::call('demo:bootstrap-admin', [
            '--expected-db' => 'itfss_track_a_demo',
            '--expected-user' => 'itfss_track_a_runtime',
            '--email' => 'demo.admin@example.com',
            '--name' => 'Track A Demo Admin',
        ]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertSame(1, User::count());
        $admin = User::where('email', 'demo.admin@example.com')->firstOrFail();
        $this->assertSame('admin', $admin->role);
        $this->assertSame('Track A Demo Admin', $admin->name);
        $this->assertTrue(Hash::check($strongSecret, $admin->password));

        // Output must never echo the supplied secret, its stored hash, or connection/env details.
        $this->assertStringNotContainsString($strongSecret, $output);
        $this->assertStringNotContainsString($admin->password, $output);
        $this->assertStringNotContainsString('$2y$', $output);
        $this->assertStringNotContainsString('$2b$', $output);
        $this->assertStringNotContainsString('$argon2', $output);
        $this->assertStringNotContainsString('ADMIN_INITIAL_PASSWORD=', $output);
        $this->assertStringNotContainsString('DB_PASSWORD', $output);
        $this->assertStringNotContainsString('127.0.0.1', $output);
        $this->assertStringNotContainsString('5432', $output);
        $this->assertStringNotContainsString('postgresql://', $output);

        // Never runs DatabaseSeeder or DemoDataSeeder.
        $this->assertSame(0, Room::count());
        $this->assertSame(0, Section::count());
        $this->assertSame(0, Subject::count());
        $this->assertSame(0, Faculty::count());
    }

    #[Test]
    public function it_refuses_plaintext_password_cli_arguments(): void
    {
        $command = new DemoAdminBootstrapCommand(
            static fn (string $db, ?string $user): array => [
                'database' => $db !== '' ? $db : 'itfss_track_a_demo',
                'user' => $user ?? 'itfss_track_a_runtime',
                'is_superuser' => false,
            ]
        );
        $this->app->make(ConsoleKernelContract::class)->registerCommand($command);

        $definition = $command->getDefinition();
        $this->assertFalse($definition->hasOption('password'));
        foreach (array_keys($definition->getOptions()) as $optionName) {
            $this->assertStringNotContainsString('password', strtolower($optionName));
            $this->assertStringNotContainsString('secret', strtolower($optionName));
        }
        foreach (array_keys($definition->getArguments()) as $argumentName) {
            $this->assertStringNotContainsString('password', strtolower($argumentName));
            $this->assertStringNotContainsString('secret', strtolower($argumentName));
        }

        try {
            Artisan::call('demo:bootstrap-admin', [
                '--expected-db' => 'itfss_track_a_demo',
                '--password' => 'CliSecret#ShouldFail2026!',
            ]);
            $this->fail('Expected --password CLI option to be rejected.');
        } catch (InvalidOptionException $e) {
            $this->assertStringContainsString('--password', $e->getMessage());
        }

        $this->assertSame(0, User::count());
    }

    #[Test]
    public function it_supports_interactive_hidden_prompt_with_confirmation_and_rejects_mismatch(): void
    {
        $secretPrompts = [];
        $visiblePrompts = [];

        $spyCommand = new class($secretPrompts, $visiblePrompts) extends DemoAdminBootstrapCommand {
            /** @var array<int, string> */
            private array $secretLog;

            /** @var array<int, string> */
            private array $visibleLog;

            /**
             * @param array<int, string> $secretLog
             * @param array<int, string> $visibleLog
             */
            public function __construct(array &$secretLog, array &$visibleLog)
            {
                parent::__construct(
                    static fn (string $db, ?string $user): array => [
                        'database' => $db !== '' ? $db : 'itfss_track_a_demo',
                        'user' => $user ?? 'itfss_track_a_runtime',
                        'is_superuser' => false,
                    ]
                );
                $this->secretLog = &$secretLog;
                $this->visibleLog = &$visibleLog;
            }

            public function secret($question, $fallback = true)
            {
                $this->secretLog[] = (string) $question;

                return parent::secret($question, $fallback);
            }

            public function ask($question, $default = null)
            {
                $this->visibleLog[] = (string) $question;

                return parent::ask($question, $default);
            }
        };

        $this->app->make(ConsoleKernelContract::class)->registerCommand($spyCommand);

        $this->artisan('demo:bootstrap-admin', [
            '--expected-db' => 'itfss_track_a_demo',
            '--email' => 'interactive.admin@example.com',
        ])
            ->expectsQuestion('Enter initial administrator password (minimum 12 characters)', 'Interactive#Strong2026!')
            ->expectsQuestion('Confirm initial administrator password', 'Different#Password2026!')
            ->doesntExpectOutputToContain('Interactive#Strong2026!')
            ->doesntExpectOutputToContain('Different#Password2026!')
            ->assertExitCode(1);

        $this->assertSame(0, User::count());

        $this->artisan('demo:bootstrap-admin', [
            '--expected-db' => 'itfss_track_a_demo',
            '--email' => 'interactive.admin@example.com',
        ])
            ->expectsQuestion('Enter initial administrator password (minimum 12 characters)', 'Interactive#Strong2026!')
            ->expectsQuestion('Confirm initial administrator password', 'Interactive#Strong2026!')
            ->doesntExpectOutputToContain('Interactive#Strong2026!')
            ->doesntExpectOutputToContain('$2y$')
            ->assertExitCode(0);

        $this->assertCount(4, $secretPrompts, 'Both mismatch and success runs must use hidden secret() prompts.');
        $this->assertSame([], $visiblePrompts, 'Password input must never use visible ask() prompts.');

        $this->assertSame(1, User::count());
        $admin = User::where('email', 'interactive.admin@example.com')->firstOrFail();
        $this->assertTrue(Hash::check('Interactive#Strong2026!', $admin->password));
    }

    #[Test]
    public function it_refuses_weak_or_forbidden_passwords_without_echoing_them(): void
    {
        $this->registerCommandWithStubGuard();

        // The disallowed literal "password" must be rejected with a sanitized message.
        // Its error prose legitimately contains the English word "password" rather than
        // echoing user input, so assert rejection + sanitized text separately.
        $_ENV['ADMIN_INITIAL_PASSWORD'] = 'password';
        putenv('ADMIN_INITIAL_PASSWORD=password');

        $this->artisan('demo:bootstrap-admin', [
            '--expected-db' => 'itfss_track_a_demo',
            '--email' => 'admin@example.com',
        ])
            ->expectsOutputToContain('disallowed default or placeholder')
            ->doesntExpectOutputToContain('ADMIN_INITIAL_PASSWORD=password')
            ->assertExitCode(1);

        // Distinct forbidden and short synthetic secrets must never be echoed in output.
        foreach (['admin1234567', 'changeme1234', '123456789012', 'short123', 'Abc!12345'] as $weak) {
            $_ENV['ADMIN_INITIAL_PASSWORD'] = $weak;
            putenv("ADMIN_INITIAL_PASSWORD={$weak}");

            $this->artisan('demo:bootstrap-admin', [
                '--expected-db' => 'itfss_track_a_demo',
                '--email' => 'admin@example.com',
            ])
                ->doesntExpectOutputToContain($weak)
                ->assertExitCode(1);
        }

        $this->assertSame(0, User::count());
    }

    #[Test]
    public function it_is_idempotent_when_requested_email_is_already_the_sole_administrator(): void
    {
        $this->registerCommandWithStubGuard();

        $originalHash = Hash::make('Original#StrongPassword2026!');
        $existing = User::create([
            'name' => 'Existing Sole Admin',
            'email' => 'admin@example.com',
            'password' => $originalHash,
            'role' => 'admin',
        ]);

        $_ENV['ADMIN_INITIAL_PASSWORD'] = 'Attempted#Replacement2026!';
        putenv('ADMIN_INITIAL_PASSWORD=Attempted#Replacement2026!');

        $this->artisan('demo:bootstrap-admin', [
            '--expected-db' => 'itfss_track_a_demo',
            '--email' => 'admin@example.com',
        ])
            ->doesntExpectOutputToContain('Attempted#Replacement2026!')
            ->doesntExpectOutputToContain($originalHash)
            ->assertExitCode(0);

        $existing->refresh();
        $this->assertSame(1, User::count());
        $this->assertTrue(Hash::check('Original#StrongPassword2026!', $existing->password));
        $this->assertFalse(Hash::check('Attempted#Replacement2026!', $existing->password));
    }

    #[Test]
    public function it_refuses_when_another_admin_multiple_admins_or_non_admin_email_exists(): void
    {
        $this->registerCommandWithStubGuard();

        $_ENV['ADMIN_INITIAL_PASSWORD'] = 'TrackADemo#2026UniqueSecret!';
        putenv('ADMIN_INITIAL_PASSWORD=TrackADemo#2026UniqueSecret!');

        // Case 1: Existing unrelated administrator.
        $firstAdmin = User::create([
            'name' => 'Primary Admin',
            'email' => 'primary@example.com',
            'password' => Hash::make('Primary#Strong2026!'),
            'role' => 'admin',
        ]);

        $this->artisan('demo:bootstrap-admin', [
            '--expected-db' => 'itfss_track_a_demo',
            '--email' => 'other.admin@example.com',
        ])->assertExitCode(1);

        $this->assertSame(1, User::count());

        // Case 2: Multiple administrators (even when requested email matches one of them).
        User::create([
            'name' => 'Second Admin',
            'email' => 'second@example.com',
            'password' => Hash::make('Second#Strong2026!'),
            'role' => 'admin',
        ]);

        $this->artisan('demo:bootstrap-admin', [
            '--expected-db' => 'itfss_track_a_demo',
            '--email' => 'primary@example.com',
        ])->assertExitCode(1);

        $this->assertSame(2, User::count());
        $firstAdmin->refresh();
        $this->assertTrue(Hash::check('Primary#Strong2026!', $firstAdmin->password));

        // Case 3: Requested email belongs to a non-admin account (after clearing admins).
        User::where('role', 'admin')->delete();
        $nonAdmin = User::create([
            'name' => 'Non Admin User',
            'email' => 'staff@example.com',
            'password' => Hash::make('Staff#Strong2026!'),
            'role' => 'faculty',
        ]);

        $this->artisan('demo:bootstrap-admin', [
            '--expected-db' => 'itfss_track_a_demo',
            '--email' => 'staff@example.com',
        ])->assertExitCode(1);

        $nonAdmin->refresh();
        $this->assertSame('faculty', $nonAdmin->role);
        $this->assertTrue(Hash::check('Staff#Strong2026!', $nonAdmin->password));
    }
}
