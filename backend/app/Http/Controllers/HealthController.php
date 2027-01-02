<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class HealthController extends Controller
{
    /**
     * Database-backed readiness endpoint (GET /up).
     *
     * Verifies that the default database connection is reachable using a
     * minimal read-only query (`SELECT 1`). Returns a fixed sanitized JSON
     * payload so unauthenticated callers never observe credentials, DSNs,
     * hostnames, SQLSTATE messages, or stack traces.
     */
    public function show(): JsonResponse
    {
        try {
            DB::connection()->select('SELECT 1');

            return response()
                ->json([
                    'status' => 'ok',
                    'database' => 'connected',
                ], 200)
                ->header('Cache-Control', 'no-store, private');
        } catch (Throwable) {
            Log::warning('Database readiness check failed.', [
                'check' => 'database_readiness',
            ]);

            return response()
                ->json([
                    'status' => 'unavailable',
                    'database' => 'unavailable',
                ], 503)
                ->header('Cache-Control', 'no-store, private');
        }
    }
}
