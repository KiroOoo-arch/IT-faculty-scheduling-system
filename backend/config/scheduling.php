<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Schedule generation lock
    |--------------------------------------------------------------------------
    |
    | Generation runs the AI engine and then writes a draft, and the engine
    | reads its cross-section constraints from the database at the start of
    | that run. Two sections generated for the same term at the same time would
    | therefore both read the database before either draft existed, and both
    | could claim the same faculty member or room. This lock serialises
    | generation within an academic term, so every run sees the drafts written
    | by the runs before it.
    |
    | The lock lives in the cache store, which must be shared across the app's
    | processes for this to be a cross-process guarantee (the `database` store
    | is configured by default; an in-process store such as `array` only
    | protects a single process).
    |
    | `ttl`  seconds the lock may be held before it expires on its own, so a
    |        crashed request cannot block the term forever.
    | `wait` seconds to wait for a contended lock before giving up with a 409.
    |
    */

    'generation_lock' => [
        'ttl' => (int) env('SCHEDULE_GENERATION_LOCK_TTL', 180),
        'wait' => (int) env('SCHEDULE_GENERATION_LOCK_WAIT', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Solver-input coordination lock (SEC-SCHED-BATCH-04B)
    |--------------------------------------------------------------------------
    |
    | Every write that can change an input the scheduling solver reads takes one
    | of two cache locks, always in the same order (global first, then the term),
    | and generation holds both for its whole run:
    |
    |   `scheduling-inputs:global` - faculty records and qualifications,
    |       availability, rooms, subjects and the midday-break settings.
    |   `schedule-generation:{year}:{semester}` - the term's sections,
    |       section-subject assignments and live schedules/sessions.
    |
    | These values are the *mutation* lease: a short write inside one request.
    | The generation lease is `scheduling.generation_lock` above and is longer
    | on purpose, because a batch may run for `scheduling.batch.timeout`. No
    | lock is renewed, so a request that outlives its own lease loses protection
    | silently - keep `ttl` comfortably above the longest mutation.
    |
    | Either value is only a cross-process guarantee on a shared store (see the
    | `generation_lock` note above): an in-process store such as `array`
    | coordinates one PHP process and nothing else.
    |
    | `require_shared_store` refuses to coordinate at all when the default cache
    | store cannot be shared (array, octane, failover, null) outside the
    | local/testing environments: the request is answered 503 `lock_unavailable`
    | instead of acquiring a lock that protects nothing. `failover` is refused
    | because it silently falls through to `array` when its first store fails.
    | Leave it on in production; turn it off only for a deliberately
    | single-process deployment.
    |
    */

    'input_lock' => [
        'ttl' => (int) env('SCHEDULING_INPUT_LOCK_TTL', 30),
        'wait' => (int) env('SCHEDULING_INPUT_LOCK_WAIT', 10),
        'require_shared_store' => (bool) env('SCHEDULING_INPUT_LOCK_REQUIRE_SHARED_STORE', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | AI scheduling engine
    |--------------------------------------------------------------------------
    |
    | Where the FastAPI engine listens. This used to be a literal
    | "http://127.0.0.1:8001" inside ScheduleController, which meant the
    | deployed backend could only ever talk to an engine on its own loopback —
    | the one place the engine is bound and the one place a browser can never
    | reach. Reading it from configuration lets a deployment point at the
    | engine's real internal address without editing code, and keeps the
    | address out of every response body.
    |
    | Every request carries a shared-secret bearer token (H3): the token comes
    | from AI_ENGINE_AUTH_TOKEN and the engine requires it on every data-bearing
    | route. Network placement still matters — the token protects the API, not
    | the transport — so the engine stays on a private/internal network.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Term-level batch generation (SEC-SCHED-BATCH-01)
    |--------------------------------------------------------------------------
    |
    | The batch runs one solve per section that has no live schedule yet, so the
    | single-section timeout would abort a healthy run. `timeout` is the bound on
    | the whole engine call (still bounded — never unbounded) and `max_sections`
    | refuses a term that cannot finish inside a synchronous request rather than
    | letting it run until the web server kills it. Beyond that bound a queued
    | architecture is required and this endpoint says so instead of guessing.
    |
    */

    'batch' => [
        'timeout' => (int) env('AI_ENGINE_BATCH_TIMEOUT', 300),
        'max_sections' => (int) env('SCHEDULE_BATCH_MAX_SECTIONS', 25),
    ],

    'ai_engine' => [
        'url' => rtrim(env('AI_ENGINE_URL', 'http://127.0.0.1:8001'), '/'),
        'timeout' => (int) env('AI_ENGINE_TIMEOUT', 30),
        // Shared secret sent as `Authorization: Bearer ...`. Never hardcode it;
        // the empty default makes the client fail closed when it is unset.
        'token' => env('AI_ENGINE_AUTH_TOKEN'),
        // Optional path to a PEM CA certificate/bundle trusted when verifying
        // an internal HTTPS AI engine (e.g. https://engine:8001). Verification
        // is never disabled: null/empty falls back to the system CA store.
        'ca_bundle' => env('AI_ENGINE_CA_BUNDLE'),
    ],

];
