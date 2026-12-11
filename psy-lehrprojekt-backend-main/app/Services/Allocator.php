<?php

namespace App\Services;

use App\Models\Student;
use App\Support\RosterHash;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Binds a student to a trial arm, once, at the moment they accept the
 * disclaimer.
 *
 * This class deliberately knows NOTHING about what the arms do. It never
 * mentions retrieval, prompts or the knowledge base, and nothing here should
 * ever import KbRetriever or TutorPrompt. Keeping the randomiser blind to the
 * treatment is what stops the allocation from accidentally depending on it -
 * the same reason a trial uses a separate randomisation service rather than
 * letting the treating clinician compute the assignment.
 *
 * It also means the treatment can keep changing (the answer shape, the prompt,
 * the retrieval parameters) without touching a line of this file.
 */
class Allocator
{
    /**
     * Allocation happens in 'test' at once, and in 'study' only from the
     * opening instant on (STUDY_OPENS_AT). 'off' leaves arm = NULL.
     */
    public static function enabled(): bool
    {
        $phase = config('study.phase');

        if ($phase === 'test') {
            return true;
        }

        if ($phase !== 'study') {
            return false;
        }

        $opens = self::opensAt();

        return $opens !== null && ! now()->lessThan($opens);
    }

    /** The opening instant, or null when unset or unparseable. */
    public static function opensAt(): ?Carbon
    {
        $raw = trim((string) config('study.opens_at'));

        if ($raw === '') {
            return null;
        }

        try {
            return Carbon::parse($raw);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * off | test | armed (study, before the opening instant) | open |
     * misconfigured (study with no usable opening instant: never opens).
     */
    public static function state(): string
    {
        $phase = config('study.phase');

        if ($phase === 'test') {
            return 'test';
        }

        if ($phase !== 'study') {
            return 'off';
        }

        if (self::opensAt() === null) {
            return 'misconfigured';
        }

        return self::enabled() ? 'open' : 'armed';
    }

    /**
     * In an open study, a student without an arm must go through the
     * disclaimer before anything else. GET /student reports them as not
     * registered and POST /messages refuses them, so "every study message has
     * an arm" holds by construction - it replaces a mass `registered = 0`
     * reset whose ordering could silently leave students chatting unallocated
     * (= answered as control).
     *
     * A deactivated account is left out: it can never chat, so sending it
     * through the disclaimer would only put someone in the randomisation list
     * who cannot produce data. POST /messages refuses it with 403 as before.
     */
    public static function mustAllocate(Student $student): bool
    {
        return config('study.phase') === 'study' && self::enabled() && $student->arm === null
            && (bool) $student->activated;
    }

    /** bachelor | master from the roster, or null when the uid is not on it. */
    public static function levelFor(string $uid): ?string
    {
        return DB::table('roster')->where('uid_hash', RosterHash::of($uid))->value('status');
    }

    /**
     * Whether the student sent at least one message before the cut-off: the
     * opening instant in the study, or "ever" when none is set (test phase).
     *
     * history.created_at holds UTC wall-clock strings (APP_TIMEZONE=UTC), and
     * the query grammar formats a date binding AS IS, without converting it.
     * An opening instant written with +01:00 must therefore be moved to the
     * app timezone first, or the cut-off is an hour off.
     */
    public static function priorUse(Student $student): bool
    {
        if (! $student->id) {
            return false;
        }

        $query = DB::table('history')->where('student_id', $student->id);

        $opens = self::opensAt();
        if ($opens !== null) {
            $query->where('created_at', '<',
                $opens->copy()->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s'));
        }

        return $query->exists();
    }

    /**
     * The stratum this student is allocated in: {level}-{returning|new}, or
     * the unknown stratum when the uid is not on the roster. Absence is a
     * normal outcome, not an error: the student is allocated and flagged,
     * never turned away. Both facts are fixed before the study opens - the
     * roster is imported beforehand and prior use only counts messages before
     * the opening instant - so reading them at the disclaimer is the same as
     * a snapshot taken at midnight.
     */
    public static function stratumFor(Student $student): string
    {
        $level = self::levelFor((string) $student->uid);

        if ($level === null) {
            return (string) config('study.unknown_stratum');
        }

        return $level.'-'.(self::priorUse($student) ? 'returning' : 'new');
    }

    /**
     * Claim the next slot in this student's stratum and bind it to them.
     *
     * Idempotent: a student who already holds an arm keeps it. That matters
     * more than it looks - a double-submitted disclaimer must not consume two
     * slots, and must never re-randomise someone who has already started.
     *
     * Returns the arm, or null when nothing is allocated: phase 'off', a study
     * that has not opened yet, or a deactivated account (see mustAllocate).
     */
    public static function allocate(Student $student): ?string
    {
        if (! self::enabled() || ! $student->activated) {
            return null;
        }

        return DB::transaction(function () use ($student) {
            $phase = (string) config('study.phase');

            //Serialise concurrent registers for the SAME uid. Without this two
            //simultaneous disclaimer submissions both read arm = NULL, both
            //claim, and one loses to the unique(phase, claimed_uid) index with
            //an exception rather than simply returning the arm it already has.
            $locked = Student::where('id', $student->id)->lockForUpdate()->first();

            if ($locked && $locked->arm !== null) {
                $student->arm = $locked->arm;
                $student->allocated_at = $locked->allocated_at;
                $student->stratum = $locked->stratum;

                return $locked->arm;
            }

            //A slot this uid already holds IS its allocation, whichever students
            //row claimed it. students.uid has no unique index, so a NEW student
            //whose disclaimer is submitted twice can get two rows before either
            //request sees the other, and the row lock above cannot serialise
            //two different rows. One row wins the envelope. The other used to
            //keep arm = NULL, be sent back to the disclaimer, and then fail on
            //unique(phase, claimed_uid) at every retry - out of the study for good.
            $held = DB::table('allocation_slot')
                ->where('phase', $phase)
                ->where('claimed_uid', $student->uid)
                ->first();

            if ($held) {
                $student->arm = $held->arm;
                $student->allocated_at = $held->claimed_at;
                $student->stratum = $held->stratum;
                self::freshBudget($student, $phase);
                $student->save();

                Log::warning('Allocator: a second students row adopted the slot its uid holds', [
                    'phase' => $phase,
                    'stratum' => $held->stratum,
                    'seq' => $held->seq,
                ]);

                return $held->arm;
            }

            $stratum = self::stratumFor($student);

            $query = DB::table('allocation_slot')
                ->where('phase', $phase)
                ->where('stratum', $stratum)
                ->whereNull('claimed_uid')
                ->orderBy('seq');

            //SKIP LOCKED keeps two students arriving in the same second from
            //queueing on the same row; MariaDB 11.4 on the pod supports it.
            //Laravel 11 names the driver 'mysql' or 'mariadb' depending on
            //DB_CONNECTION, and both reach the same server, so both get the
            //lock. SQLite (the test connection) has no such syntax and
            //serialises writes anyway, so the hint is simply omitted there.
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $query->lock('FOR UPDATE SKIP LOCKED');
            }

            $slot = $query->first();

            if (! $slot) {
                //Improvising an allocation here would be far worse than an
                //outage: it would produce a participant who is in the study but
                //not in the randomisation list. Seed the sequence generously and
                //treat this as the alarm it is.
                Log::error('Allocator: sequence exhausted', [
                    'phase' => $phase,
                    'stratum' => $stratum,
                ]);

                abort(503, 'allocation sequence exhausted');
            }

            //Only an unclaimed slot may be stamped. Under the row lock above
            //this always matches; the condition is what stops a lock that did
            //not apply from silently handing two students the same envelope
            //and erasing the first claim from the ledger.
            $stamped = DB::table('allocation_slot')
                ->where('id', $slot->id)
                ->whereNull('claimed_uid')
                ->update([
                    'claimed_uid' => $student->uid,
                    'claimed_at' => now(),
                    'updated_at' => now(),
                ]);

            if ($stamped !== 1) {
                Log::error('Allocator: slot claimed concurrently', [
                    'phase' => $phase,
                    'stratum' => $stratum,
                    'seq' => $slot->seq,
                ]);

                abort(503, 'allocation conflict, please retry');
            }

            $student->arm = $slot->arm;
            $student->allocated_at = now();
            $student->stratum = $stratum;
            self::freshBudget($student, $phase);

            //saved HERE, inside the claim transaction. Stamping the arm outside
            //it would let a crash between the two leave a claimed slot whose
            //student has no arm - a participant in the randomisation list but
            //not in the study.
            $student->save();

            Log::info('Allocator: slot claimed', [
                'phase' => $phase,
                'stratum' => $stratum,
                'seq' => $slot->seq,
                'arm' => $slot->arm,
            ]);

            return $slot->arm;
        });
    }

    /**
     * A fresh budget for the study, counted from allocation - the
     * preregistration's "fresh budget at go-live", since no message can
     * precede allocation. Test-phase rehearsals keep their budget.
     */
    private static function freshBudget(Student $student, string $phase): void
    {
        $limit = (int) config('study.token_limit');
        if ($phase === 'study' && $limit > 0) {
            $student->token_limit = $limit;
            $student->token_left = $limit;
        }
    }

    /**
     * Undo every test-phase allocation so the rehearsal can run again. Used by
     * POST /study/reset and by `study:seed-test --force`.
     *
     * Releases two kinds of student: those holding a claimed test slot, and
     * ORPHANS - an arm with no claimed slot behind it, which is what a reseed
     * that deleted claimed rows used to leave. Missing the orphans is how a
     * reseed guard could refuse forever. Each one goes back through the
     * disclaimer (registered = 0), which is what triggers the next claim.
     * history rows are left alone on purpose: arm is stamped per row, so
     * earlier runs stay readable.
     *
     * Refuses outright once any STUDY slot is claimed. On a stack that has run
     * the study, "an arm with no test slot" describes a real participant.
     *
     * @return array<int,string> the released uids
     *
     * @throws \RuntimeException
     */
    public static function releaseTestPhase(): array
    {
        return DB::transaction(function () {
            if (DB::table('allocation_slot')->where('phase', 'study')->whereNotNull('claimed_uid')->exists()) {
                throw new \RuntimeException('study allocations exist on this stack - refusing to release anything');
            }

            $claimed = DB::table('allocation_slot')
                ->where('phase', 'test')
                ->whereNotNull('claimed_uid')
                ->pluck('claimed_uid')
                ->all();

            $orphans = DB::table('students')
                ->whereNotNull('arm')
                ->whereNotIn('uid', $claimed)
                ->pluck('uid')
                ->all();

            $uids = array_values(array_unique(array_merge($claimed, $orphans)));

            DB::table('allocation_slot')
                ->where('phase', 'test')
                ->update(['claimed_uid' => null, 'claimed_at' => null, 'updated_at' => now()]);

            if ($uids !== []) {
                DB::table('students')
                    ->whereIn('uid', $uids)
                    ->update([
                        'arm' => null,
                        'allocated_at' => null,
                        'stratum' => null,
                        'registered' => 0,
                        'token_left' => DB::raw('token_limit'),
                        'updated_at' => now(),
                    ]);
            }

            Log::info('Allocator: test phase released', ['claimed' => count($claimed), 'orphans' => count($orphans)]);

            return $uids;
        });
    }
}
