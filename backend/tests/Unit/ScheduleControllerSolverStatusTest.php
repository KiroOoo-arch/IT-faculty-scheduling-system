<?php

namespace Tests\Unit;

use App\Http\Controllers\ScheduleController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * D-01 / R-006 Option A: pure database-free unit tests for ScheduleController's
 * solver_status allowlist validation, single-section failure payload builder,
 * and batch response compatibility with `solver_unknown` and `solver_model_invalid`.
 *
 * Uses no Laravel bootstrap, no `.env`, and no database connection.
 */
class ScheduleControllerSolverStatusTest extends TestCase
{
    private ScheduleController $controller;
    private ReflectionMethod $engineResponseIsValid;
    private ReflectionMethod $buildGenerationFailurePayload;
    private ReflectionMethod $batchResponseIsValid;

    protected function setUp(): void
    {
        parent::setUp();

        $reflection = new ReflectionClass(ScheduleController::class);
        $this->controller = $reflection->newInstanceWithoutConstructor();
        $this->engineResponseIsValid = $reflection->getMethod('engineResponseIsValid');
        $this->buildGenerationFailurePayload = $reflection->getMethod('buildGenerationFailurePayload');
        $this->batchResponseIsValid = $reflection->getMethod('batchResponseIsValid');
    }

    public function test_unknown_engine_response_with_allowlisted_solver_status_is_valid_and_preserved(): void
    {
        $engineResult = [
            'status' => 'UNKNOWN',
            'solver_status' => 'UNKNOWN',
            'message' => 'The scheduling engine could not determine a feasible schedule within its time budget.',
            'sessions' => [
                [
                    'subject_id' => 10,
                    'session_type' => 'lecture',
                    'is_scheduled' => false,
                    'reason' => 'The scheduling engine ran out of time before it could place this session.',
                ],
            ],
        ];

        $this->assertTrue($this->engineResponseIsValid->invoke($this->controller, $engineResult));

        $payload = $this->buildGenerationFailurePayload->invoke(
            $this->controller,
            $engineResult,
            $engineResult['message'],
        );

        $this->assertSame([
            'status' => 'UNKNOWN',
            'message' => $engineResult['message'],
            'solver_status' => 'UNKNOWN',
        ], $payload);
    }

    public function test_model_invalid_engine_response_is_valid_and_preserved_without_infeasible_relabel(): void
    {
        $engineResult = [
            'status' => 'MODEL_INVALID',
            'solver_status' => 'MODEL_INVALID',
            'message' => 'The scheduling model was rejected as invalid by the solver.',
            'sessions' => [
                [
                    'subject_id' => 10,
                    'session_type' => 'lecture',
                    'is_scheduled' => false,
                    'reason' => 'The scheduling model was rejected as invalid by the solver.',
                ],
            ],
        ];

        $this->assertTrue($this->engineResponseIsValid->invoke($this->controller, $engineResult));

        $payload = $this->buildGenerationFailurePayload->invoke(
            $this->controller,
            $engineResult,
            $engineResult['message'],
        );

        $this->assertSame([
            'status' => 'MODEL_INVALID',
            'message' => $engineResult['message'],
            'solver_status' => 'MODEL_INVALID',
        ], $payload);
        $this->assertNotSame('INFEASIBLE', $payload['status']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function allowlistedSolverStatuses(): array
    {
        return [
            'OPTIMAL' => ['OPTIMAL'],
            'FEASIBLE' => ['FEASIBLE'],
            'INFEASIBLE' => ['INFEASIBLE'],
            'UNKNOWN' => ['UNKNOWN'],
            'MODEL_INVALID' => ['MODEL_INVALID'],
        ];
    }

    #[DataProvider('allowlistedSolverStatuses')]
    public function test_all_allowlisted_solver_statuses_are_accepted(string $solverStatus): void
    {
        $engineResult = [
            'status' => 'INFEASIBLE',
            'solver_status' => $solverStatus,
            'message' => 'No sessions could be scheduled.',
            'sessions' => [],
        ];

        $this->assertTrue($this->engineResponseIsValid->invoke($this->controller, $engineResult));

        $payload = $this->buildGenerationFailurePayload->invoke(
            $this->controller,
            $engineResult,
            $engineResult['message'],
        );

        $this->assertSame($solverStatus, $payload['solver_status']);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidSolverStatuses(): array
    {
        return [
            'unrecognized string' => ['TIMEOUT_EXCEEDED'],
            'lowercase string' => ['unknown'],
            'empty string' => [''],
            'integer' => [42],
            'boolean' => [true],
            'array' => [['UNKNOWN']],
            'script payload' => ['<script>alert(1)</script>'],
        ];
    }

    #[DataProvider('invalidSolverStatuses')]
    public function test_unrecognized_or_malformed_solver_status_is_rejected_and_never_forwarded(mixed $badStatus): void
    {
        $engineResult = [
            'status' => 'UNKNOWN',
            'solver_status' => $badStatus,
            'message' => 'Engine message.',
            'sessions' => [],
        ];

        $this->assertFalse($this->engineResponseIsValid->invoke($this->controller, $engineResult));

        $payload = $this->buildGenerationFailurePayload->invoke(
            $this->controller,
            $engineResult,
            'Engine message.',
        );

        $this->assertArrayNotHasKey('solver_status', $payload);
        $this->assertSame([
            'status' => 'UNKNOWN',
            'message' => 'Engine message.',
        ], $payload);
    }

    public function test_older_engine_response_without_solver_status_remains_compatible(): void
    {
        $omitted = [
            'status' => 'INFEASIBLE',
            'message' => 'No sessions could be scheduled.',
            'sessions' => [],
        ];
        $nullable = [
            'status' => 'UNKNOWN',
            'solver_status' => null,
            'message' => null,
            'sessions' => [],
        ];

        $this->assertTrue($this->engineResponseIsValid->invoke($this->controller, $omitted));
        $this->assertTrue($this->engineResponseIsValid->invoke($this->controller, $nullable));

        $omittedPayload = $this->buildGenerationFailurePayload->invoke(
            $this->controller,
            $omitted,
            'No sessions could be scheduled.',
        );
        $this->assertSame([
            'status' => 'INFEASIBLE',
            'message' => 'No sessions could be scheduled.',
        ], $omittedPayload);
        $this->assertArrayNotHasKey('solver_status', $omittedPayload);

        $nullPayload = $this->buildGenerationFailurePayload->invoke(
            $this->controller,
            $nullable,
            'The scheduling engine could not determine a schedule within its time budget.',
        );
        $this->assertArrayNotHasKey('solver_status', $nullPayload);
        $this->assertSame('UNKNOWN', $nullPayload['status']);
    }

    public function test_batch_validator_accepts_solver_unknown_and_solver_model_invalid_abort_responses(): void
    {
        foreach ([
            ['solver_unknown', 'UNKNOWN'],
            ['solver_model_invalid', 'MODEL_INVALID'],
        ] as [$category, $status]) {
            $batchResult = [
                'ok' => false,
                'term' => [
                    'academic_year' => '2026-2027',
                    'semester_name' => '1st Semester',
                ],
                'failure_category' => $category,
                'sections' => [
                    [
                        'section_id' => 11,
                        'status' => 'failed',
                        'engine_status' => $status,
                        'solver_status' => $status,
                        'reason' => "Batch aborted with {$status}.",
                    ],
                ],
                'generated' => [],
                'preserved' => [],
                'order' => [11],
                'validation' => ['passed' => false],
                'diagnostics' => [
                    [
                        'section_id' => 11,
                        'status' => $status,
                        'solver_status' => $status,
                        'reason' => "Batch aborted with {$status}.",
                    ],
                ],
                'fairness_note' => null,
            ];

            $this->assertTrue($this->batchResponseIsValid->invoke(
                $this->controller,
                $batchResult,
                '2026-2027',
                '1st Semester',
                [11],
            ));
        }
    }
}
