<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trial phase
    |--------------------------------------------------------------------------
    |
    | off   - no allocation happens; /register behaves exactly as it did before
    |         and every student keeps arm = NULL.
    | test  - allocation runs against the 'test' sequence, and the reset
    |         endpoint is enabled.
    | study - allocation runs against the 'study' sequence. Reset is refused.
    |
    | The reset refusal is the important one: releasing slots mid-study would
    | silently re-randomise a participant, which is the one failure in this
    | system that invalidates data without producing an error.
    |
    */

    'phase' => env('STUDY_PHASE', 'off'),

    /*
    | Comma-separated u:account IDs allowed to read the allocation monitor and
    | (in the test phase) trigger a reset. Shibboleth has already authenticated
    | the uid by the time the request reaches Laravel, so an allowlist is the
    | whole access check - there is no second credential to get wrong.
    */

    'admin_uids' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('STUDY_ADMIN_UIDS', ''))
    ))),

    /*
    | Stratum used when a uid is absent from the roster (late enrolment, staff,
    | a curious colleague). They are allocated normally and flagged, never
    | turned away; the pre-registration excludes them from the primary analysis.
    */

    'unknown_stratum' => 'unknown',

    /*
    | When the real study opens, as an ISO 8601 instant WITH its offset, e.g.
    | 2026-12-14T00:00:00+01:00 (midnight in Vienna). In the 'study' phase
    | nothing is allocated before this instant: the stack can be deployed and
    | seeded days ahead ("armed") and opens by the clock, with nobody at a
    | keyboard. Unset or unparseable in 'study' = never opens (the monitor says
    | so). Ignored in 'test', which allocates at once.
    |
    | The same instant is the cut-off for prior use: a student is 'returning'
    | if they sent at least one message before it.
    */

    'opens_at' => env('STUDY_OPENS_AT'),

    /*
    | Key for the roster's HMAC-SHA256 of each u:account ID. The roster on the
    | pod holds only these hashes and the level, so the u:account IDs of
    | students who never use StatsBot are not readable here. Same key in the
    | macOS Keychain (statsbot-roster-key) for building the import file.
    */

    'roster_key' => env('ROSTER_KEY'),

    /*
    | The study's per-student token budget. Every student gets a fresh budget
    | of this size at the moment they are allocated in the 'study' phase (the
    | preregistration's "fresh budget at go-live": no message can precede
    | allocation). 0 = leave the budget alone.
    */

    'token_limit' => (int) env('TOKEN_LIMIT', 0),

    /*
    |--------------------------------------------------------------------------
    | Arms
    |--------------------------------------------------------------------------
    |
    | Three arms, but two factors - there is no "citations without retrieval"
    | cell:
    |
    |                     retrieves   shows sources
    |   no_rag            no          no
    |   rag_nonsalient    yes         no
    |   rag_salient       yes         yes
    |
    | Code asks the factor question (App\Support\StudyArm::retrieves() /
    | showsSources()), never "which arm is this". That is what keeps the two RAG
    | arms the same tutor: up to the moment the answer is displayed, nothing can
    | tell them apart - same retrieval, same prompt, byte-identical Azure call.
    |
    | Keys are the values stored in allocation_slot.arm, students.arm and
    | history.arm. A NULL or unlisted arm (every pre-trial student, or the
    | two-arm pilot's old 'rag') gets control behaviour.
    |
    */

    'arms' => [
        'no_rag' => ['retrieves' => false, 'shows_sources' => false],
        'rag_nonsalient' => ['retrieves' => true, 'shows_sources' => false],
        'rag_salient' => ['retrieves' => true, 'shows_sources' => true],
    ],

    /*
    | Internal testing only. Lets the per-arm test URLs (/rag-pilot-test/salient/
    | etc.) pin the arm for a request, so one tester can try all three.
    |
    | A pinned arm is REFUSED (403), not ignored, unless this is true AND the
    | phase is exactly 'test'. Ignoring it would quietly answer a tester under
    | the wrong arm; honouring it anywhere else would let a student switch arms.
    |
    | This guards the stack it runs on, not the study: a test stack left up
    | during the study is still reachable by every u:account Shibboleth admits.
    | Lock it down or take it down at go-live.
    */

    'arm_override' => (bool) env('STUDY_ARM_OVERRIDE', false),

];
