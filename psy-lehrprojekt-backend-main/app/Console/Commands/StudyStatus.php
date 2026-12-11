<?php

namespace App\Console\Commands;

use App\Services\Allocator;
use App\Support\RosterHash;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The go-live checks in the pod Terminal, without a browser: phase and
 * opening state, roster rows per level, whether ROSTER_KEY matches existing
 * accounts, and the seeded sequences with their fingerprints.
 *
 * Allocation facts only - like the monitor, it never shows outcomes by arm.
 */
class StudyStatus extends Command
{
    protected $signature = 'study:status';

    protected $description = 'Show the study phase, roster health and seeded sequences';

    public function handle(): int
    {
        $state = Allocator::state();
        $opens = Allocator::opensAt();
        $this->line('phase '.config('study.phase').' | state '.strtoupper($state)
            .($opens ? ' | opens '.$opens->toIso8601String() : '')
            .' | now '.now()->toIso8601String());
        $this->line('arm override '.(config('study.arm_override') ? 'ON (test stacks only!)' : 'off')
            .' | admins '.implode(',', config('study.admin_uids')).' | token limit '.config('study.token_limit'));

        $levels = DB::table('roster')->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status')->all();
        $this->line('roster: bachelor '.(int) ($levels['bachelor'] ?? 0).', master '.(int) ($levels['master'] ?? 0)
            .' | ROSTER_KEY '.(RosterHash::configured() ? 'set' : 'MISSING'));

        if (RosterHash::configured()) {
            $hashes = DB::table('students')->pluck('uid')->map(fn ($u) => RosterHash::of((string) $u))->all();
            $on = 0;
            foreach (array_chunk($hashes, 500) as $chunk) {
                $on += DB::table('roster')->whereIn('uid_hash', $chunk)->count();
            }
            $this->line('existing accounts on the roster: '.$on.' of '.count($hashes)
                .($on === 0 && $hashes !== [] ? '  <-- KEY OR NORMALISATION WRONG: everyone would be "unknown"' : ''));
        }

        $phase = config('study.phase') === 'test' ? 'test' : 'study';
        $rows = DB::table('allocation_slot')->where('phase', $phase)->orderBy('stratum')->orderBy('seq')->get()->groupBy('stratum');
        if ($rows->isEmpty()) {
            $this->line("no $phase slots seeded");
        }
        foreach ($rows as $stratum => $slots) {
            $this->line(sprintf('%-19s %5d seeded %5d claimed  sha256 %s', $stratum, $slots->count(),
                $slots->whereNotNull('claimed_uid')->count(),
                substr(hash('sha256', $slots->pluck('arm')->implode(',')), 0, 12)));
        }

        return self::SUCCESS;
    }
}
