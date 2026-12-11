<?php

namespace Tests\Feature;

use App\Console\Commands\StudySeedStudy;
use App\Models\Student;
use App\Services\Allocator;
use App\Support\RosterHash;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The real study: opens by the clock, strata from the hashed roster + prior use
 * before the opening instant, the no-arm guard, the fresh budget, and the
 * one-time study sequence.
 */
class StudyOpeningTest extends TestCase
{
    use RefreshDatabase;

    private const OPENS = '2026-12-14T00:00:00+01:00';   // midnight Vienna = 23:00 UTC on the 13th

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'study.phase' => 'study',
            'study.opens_at' => self::OPENS,
            'study.roster_key' => 'test-roster-key',
            'study.admin_uids' => ['u:admin'],
            'study.token_limit' => 500000,
        ]);
        Carbon::setTestNow('2026-12-14 08:00:00');      // UTC: the study is open

        $_SERVER['givenName'] = 'Test';
        $_SERVER['sn'] = 'Student';
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        unset($_SERVER['uid'], $_SERVER['givenName'], $_SERVER['sn']);
        parent::tearDown();
    }

    private function roster(string $uid, string $level): void
    {
        DB::table('roster')->insert(['uid_hash' => RosterHash::of($uid), 'status' => $level, 'provenance' => 'test',
            'created_at' => now(), 'updated_at' => now()]);
    }

    /** @param array<int,string> $arms */
    private function slots(string $stratum, array $arms, string $phase = 'study'): void
    {
        foreach ($arms as $i => $arm) {
            DB::table('allocation_slot')->insert(['phase' => $phase, 'stratum' => $stratum, 'seq' => $i + 1, 'arm' => $arm,
                'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** A student who accepted the disclaimer before the study (registered, no arm). */
    private function existing(string $uid, int $tokens = 50000): Student
    {
        $s = new Student;
        $s->uid = $uid;
        $s->firstname = 'E';
        $s->lastname = 'X';
        $s->token_limit = $tokens;
        $s->token_left = 123;
        $s->activated = true;
        $s->registered = true;
        $s->save();

        return $s;
    }

    /** A message row at a UTC wall-clock time, as Laravel writes them. */
    private function messageAt(Student $s, string $utc): void
    {
        DB::table('history')->insert(['student_id' => $s->id, 'sent' => 'q', 'received' => 'a', 'prompt_tokens' => 1,
            'completion_tokens' => 1, 'total_tokens' => 2, 'started' => 1, 'created_at' => $utc, 'updated_at' => $utc]);
    }

    private function register(string $uid): \Illuminate\Testing\TestResponse
    {
        $_SERVER['uid'] = $uid;

        return $this->postJson('/api/register', []);
    }

    public function test_the_study_is_armed_before_the_opening_instant_and_allocates_nothing(): void
    {
        Carbon::setTestNow('2026-12-13 22:59:59');      // one second before midnight Vienna
        $this->slots('bachelor-new', ['rag_salient']);
        $this->roster('u:one', 'bachelor');

        $this->assertSame('armed', Allocator::state());
        $this->register('u:one')->assertSuccessful();

        $this->assertNull(DB::table('students')->where('uid', 'u:one')->value('arm'));
        $this->assertSame(0, DB::table('allocation_slot')->whereNotNull('claimed_uid')->count());
    }

    public function test_the_study_opens_by_the_clock(): void
    {
        Carbon::setTestNow('2026-12-13 23:00:00');      // exactly midnight Vienna
        $this->slots('bachelor-new', ['rag_salient']);
        $this->roster('u:one', 'bachelor');

        $this->assertSame('open', Allocator::state());
        $this->register('u:one')->assertSuccessful();

        $this->assertSame('rag_salient', DB::table('students')->where('uid', 'u:one')->value('arm'));
    }

    public function test_a_study_without_a_usable_opening_instant_never_opens(): void
    {
        foreach (['', 'next monday-ish nonsense'] as $bad) {
            config(['study.opens_at' => $bad]);
            $this->assertSame('misconfigured', Allocator::state());
            $this->assertFalse(Allocator::enabled());
        }
    }

    public function test_prior_use_counts_only_messages_before_the_opening_instant_in_vienna_time(): void
    {
        $this->slots('bachelor-returning', ['no_rag']);
        $this->slots('bachelor-new', ['rag_salient', 'rag_nonsalient']);
        foreach (['u:late', 'u:early', 'u:never'] as $uid) {
            $this->roster($uid, 'bachelor');
        }

        // 23:30 UTC on the 13th is 00:30 on D in Vienna: AFTER the opening, not prior use.
        // A cut-off compared without converting +01:00 to UTC would count it.
        $late = $this->existing('u:late');
        $this->messageAt($late, '2026-12-13 23:30:00');
        // 22:30 UTC is 23:30 on the 13th in Vienna: before the opening -> returning
        $early = $this->existing('u:early');
        $this->messageAt($early, '2026-12-13 22:30:00');

        $this->register('u:late')->assertSuccessful();
        $this->register('u:early')->assertSuccessful();
        $this->register('u:never')->assertSuccessful();

        $stratum = fn ($uid) => DB::table('students')->where('uid', $uid)->value('stratum');
        $this->assertSame('bachelor-new', $stratum('u:late'));
        $this->assertSame('bachelor-returning', $stratum('u:early'));
        $this->assertSame('bachelor-new', $stratum('u:never'));
        $this->assertSame('no_rag', DB::table('students')->where('uid', 'u:early')->value('arm'));
    }

    public function test_an_unallocated_student_is_sent_to_the_disclaimer_and_cannot_chat(): void
    {
        $this->slots('master-new', ['rag_nonsalient']);
        $this->roster('u:old', 'master');
        $this->existing('u:old');
        $_SERVER['uid'] = 'u:old';

        // registered before the study, no arm: the open study asks again
        $this->getJson('/api/student')->assertOk()->assertJsonPath('registered', false);
        $this->postJson('/api/messages', ['messages' => [['role' => 'user', 'content' => 'hi']], 'started' => 1])
            ->assertStatus(409);

        $this->register('u:old')->assertSuccessful();
        $this->getJson('/api/student')->assertOk()->assertJsonPath('registered', true)
            ->assertJsonMissingPath('arm')->assertJsonMissingPath('stratum');
    }

    public function test_the_guard_is_off_before_the_opening_and_in_the_test_phase(): void
    {
        $this->existing('u:old');
        $_SERVER['uid'] = 'u:old';

        Carbon::setTestNow('2026-12-13 12:00:00');      // armed
        $this->getJson('/api/student')->assertJsonPath('registered', true);

        config(['study.phase' => 'test']);
        Carbon::setTestNow('2026-12-14 08:00:00');
        $this->getJson('/api/student')->assertJsonPath('registered', true);
    }

    public function test_every_student_gets_a_fresh_study_budget_at_allocation(): void
    {
        $this->slots('master-new', ['no_rag']);
        $this->roster('u:old', 'master');
        $this->existing('u:old');                       // token_left 123 of 50,000

        $this->register('u:old')->assertSuccessful();

        $s = DB::table('students')->where('uid', 'u:old')->first();
        $this->assertSame(500000, (int) $s->token_limit);
        $this->assertSame(500000, (int) $s->token_left);
    }

    public function test_a_test_phase_allocation_keeps_the_budget(): void
    {
        config(['study.phase' => 'test']);
        $this->slots('master-new', ['no_rag'], 'test');
        $this->roster('u:old', 'master');
        $this->existing('u:old');

        $this->register('u:old')->assertSuccessful();

        $this->assertSame(123, (int) DB::table('students')->where('uid', 'u:old')->value('token_left'));
    }

    public function test_the_roster_stores_hashes_never_uids(): void
    {
        config(['study.phase' => 'test']);
        $this->artisan('study:roster', ['uid' => ' U:Mixed ', 'status' => 'master'])->assertSuccessful();

        $row = DB::table('roster')->first();
        $this->assertSame(RosterHash::of('u:mixed'), $row->uid_hash, 'trim + lowercase before hashing');
        $this->assertStringNotContainsString('mixed', json_encode($row));
        $this->assertSame('master', Allocator::levelFor('u:mixed'));
    }

    public function test_the_roster_import_replaces_the_roster_all_or_nothing(): void
    {
        Carbon::setTestNow('2026-12-12 10:00:00');      // armed: imports allowed
        $this->roster('u:stale', 'bachelor');
        $file = tempnam(sys_get_temp_dir(), 'roster');

        file_put_contents($file, "uid_hash,level\n".RosterHash::of('u:a').",bachelor\n".RosterHash::of('u:b').",master\n");
        $this->artisan('study:roster-import', ['file' => $file, '--provenance' => 'enrolment-2026-12-09'])->assertSuccessful();
        $this->assertSame(2, DB::table('roster')->count());
        $this->assertNull(Allocator::levelFor('u:stale'));
        $this->assertSame('master', Allocator::levelFor('u:b'));

        file_put_contents($file, RosterHash::of('u:c').",bachelor\nnot-a-hash,master\n");
        $this->artisan('study:roster-import', ['file' => $file, '--provenance' => 'x'])->assertFailed();
        $this->assertSame(2, DB::table('roster')->count(), 'a bad line must not leave a half-imported roster');

        Carbon::setTestNow('2026-12-14 08:00:00');      // open
        file_put_contents($file, RosterHash::of('u:c').",bachelor\n");
        $this->artisan('study:roster-import', ['file' => $file, '--provenance' => 'x'])->assertFailed();
        @unlink($file);
    }

    public function test_the_study_sequence_is_balanced_reproducible_and_seeded_once(): void
    {
        Carbon::setTestNow('2026-12-12 10:00:00');
        foreach (range(1, 7) as $i) {
            $this->roster("u:b$i", 'bachelor');
        }
        foreach (range(1, 4) as $i) {
            $this->roster("u:m$i", 'master');
        }

        $this->artisan('study:seed-study')->assertFailed();                                   // no seed
        $this->artisan('study:seed-study', ['--seed' => 42, '--unknown-slots' => 5])->assertSuccessful();

        $seqs = fn () => DB::table('allocation_slot')->where('phase', 'study')->orderBy('stratum')->orderBy('seq')
            ->get()->groupBy('stratum')->map(fn ($rows) => $rows->pluck('arm')->all())->all();
        $first = $seqs();

        // lengths: each level's roster count rounded up to a block, for both strata
        $this->assertCount(9, $first['bachelor-new']);
        $this->assertCount(9, $first['bachelor-returning']);
        $this->assertCount(6, $first['master-new']);
        $this->assertCount(6, $first['master-returning']);
        $this->assertCount(6, $first['unknown']);
        foreach ($first as $stratum => $arms) {
            foreach (array_chunk($arms, 3) as $block) {
                $this->assertSame(['no_rag', 'rag_nonsalient', 'rag_salient'], collect($block)->sort()->values()->all(), $stratum);
            }
        }

        $this->artisan('study:seed-study', ['--seed' => 42])->assertFailed();                 // exactly once

        DB::table('allocation_slot')->where('phase', 'study')->delete();
        $this->artisan('study:seed-study', ['--seed' => 42, '--unknown-slots' => 5])->assertSuccessful();
        $this->assertSame(array_map([StudySeedStudy::class, 'fingerprint'], $first),
            array_map([StudySeedStudy::class, 'fingerprint'], $seqs()), 'same seed, same sequences');

        DB::table('allocation_slot')->where('phase', 'study')->delete();
        $this->artisan('study:seed-study', ['--seed' => 43, '--unknown-slots' => 5])->assertSuccessful();
        $this->assertNotSame($first, $seqs());
    }

    public function test_the_study_sequence_is_never_seeded_in_the_test_phase(): void
    {
        config(['study.phase' => 'test']);
        $this->roster('u:b', 'bachelor');
        $this->roster('u:m', 'master');

        $this->artisan('study:seed-study', ['--seed' => 1])->assertFailed();
        $this->assertSame(0, DB::table('allocation_slot')->count());
    }

    public function test_the_monitor_shows_totals_margins_and_pseudonyms_in_the_study(): void
    {
        $this->slots('bachelor-new', ['rag_salient', 'no_rag', 'rag_nonsalient']);
        $this->slots('unknown', ['no_rag']);
        $this->roster('u:one', 'bachelor');
        $this->register('u:one');
        $this->register('u:walkin');

        $_SERVER['uid'] = 'u:admin';
        $json = $this->getJson('/api/study/monitor')->assertOk()
            ->assertJsonPath('state', 'open')
            ->assertJsonPath('totals.eligible.rag_salient', 1)
            ->assertJsonPath('totals.excluded.no_rag', 1)
            ->assertJsonPath('margins.bachelor.rag_salient', 1)
            ->assertJsonPath('margins.new.rag_salient', 1)
            ->assertJsonPath('balance.bachelor-new', 1)
            ->assertJsonPath('roster.accounts_on_roster.bachelor', 1)
            ->assertJsonPath('alarms.mismatches', 0)
            ->json();

        $uids = array_column($json['ledger'], 'uid');
        $this->assertContains(RosterHash::pseudonym('u:one'), $uids);
        $this->assertNotContains('u:one', $uids, 'the study ledger never shows a u:account ID');

        $html = $this->get('/api/study/monitor?format=html')->assertOk()->getContent();
        $this->assertStringContainsString('http-equiv="refresh"', $html);
        $this->assertStringNotContainsString('u:one', $html);
    }

    public function test_the_status_command_reports_the_go_live_checks(): void
    {
        Carbon::setTestNow('2026-12-12 10:00:00');
        $this->roster('u:old', 'master');
        $this->existing('u:old');

        $this->artisan('study:status')
            ->expectsOutputToContain('state ARMED')
            ->expectsOutputToContain('roster: bachelor 0, master 1 | ROSTER_KEY set')
            ->expectsOutputToContain('existing accounts on the roster: 1 of 1')
            ->assertSuccessful();
    }

    public function test_a_second_row_for_the_same_uid_adopts_the_slot_that_uid_already_holds(): void
    {
        // a double-clicked disclaimer: two students rows for one uid (students.uid
        // has no unique index), and the first one has already taken the envelope
        $this->slots('master-new', ['rag_salient', 'no_rag']);
        $this->roster('u:twice', 'master');
        $first = $this->existing('u:twice');
        $second = $this->existing('u:twice');
        $this->assertSame('rag_salient', Allocator::allocate($first));

        $this->assertSame('rag_salient', Allocator::allocate($second), 'the held envelope, not a second one');

        $second->refresh();
        $this->assertSame('rag_salient', $second->arm);
        $this->assertSame('master-new', $second->stratum);
        $this->assertNotNull($second->allocated_at);
        $this->assertSame(500000, (int) $second->token_left);
        $this->assertSame(1, DB::table('allocation_slot')->whereNotNull('claimed_uid')->count());
    }

    public function test_a_deactivated_student_is_neither_sent_to_the_disclaimer_nor_allocated(): void
    {
        $this->slots('master-new', ['no_rag']);
        $this->roster('u:off', 'master');
        $s = $this->existing('u:off');
        $s->activated = false;
        $s->save();
        $_SERVER['uid'] = 'u:off';

        $this->getJson('/api/student')->assertOk()->assertJsonPath('registered', true);
        $this->register('u:off')->assertSuccessful();
        $this->postJson('/api/messages', ['messages' => [['role' => 'user', 'content' => 'hi']], 'started' => 1])
            ->assertStatus(403);

        $this->assertNull(DB::table('students')->where('uid', 'u:off')->value('arm'));
        $this->assertSame(0, DB::table('allocation_slot')->whereNotNull('claimed_uid')->count());
    }

    public function test_the_single_uid_roster_command_refuses_once_the_study_is_open(): void
    {
        $this->assertSame('open', Allocator::state());
        $this->artisan('study:roster', ['uid' => 'u:late', 'status' => 'master'])->assertFailed();
        $this->assertSame(0, DB::table('roster')->count());

        Carbon::setTestNow('2026-12-12 10:00:00');      // armed: still allowed
        $this->artisan('study:roster', ['uid' => 'u:late', 'status' => 'master'])->assertSuccessful();
        $this->assertSame('master', Allocator::levelFor('u:late'));
    }
}
