<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Seeds the REAL study's randomisation sequences, once, from a recorded seed.
 *
 * One sequence per stratum ({bachelor,master}-{new,returning} + unknown), in
 * permuted blocks of three: every block holds each arm once, in random order,
 * so within a stratum the arms never drift more than one apart. Each level's
 * two strata are as long as that level's roster (rounded up to a block), so an
 * eligible student can never exhaust a sequence - whatever the split between
 * new and returning turns out to be.
 *
 * Reproducible: the same seed and roster sizes give the same sequences and the
 * same sha256 fingerprints, which go into the study log and are shown on the
 * monitor. Run before the opening instant ("armed"); refused in the test phase
 * and whenever a study slot already exists - there is exactly one study
 * sequence, ever.
 */
class StudySeedStudy extends Command
{
    protected $signature = 'study:seed-study
        {--seed= : integer seed, recorded in the study log}
        {--unknown-slots=300 : length of the unknown sequence (rounded up to a block)}';

    protected $description = 'Seed the study-phase allocation sequences (once)';

    public function handle(): int
    {
        if (config('study.phase') === 'test') {
            $this->error('STUDY_PHASE is "test" - the study sequence is never seeded on a rehearsal.');

            return self::FAILURE;
        }

        $seed = $this->option('seed');
        if ($seed === null || ! preg_match('/^\d+$/', (string) $seed)) {
            $this->error('--seed=<integer> is required (and goes into the study log)');

            return self::FAILURE;
        }

        if (DB::table('allocation_slot')->where('phase', 'study')->exists()) {
            $this->error('study slots already exist - the study sequence is seeded exactly once');

            return self::FAILURE;
        }

        $levels = DB::table('roster')->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status')
            ->map(fn ($n) => (int) $n)->all();
        if (($levels['bachelor'] ?? 0) === 0 || ($levels['master'] ?? 0) === 0) {
            $this->error('the roster has no bachelor or no master rows - import it first');

            return self::FAILURE;
        }

        $arms = array_keys(config('study.arms'));
        $block = count($arms);
        $round = fn (int $n) => (int) (ceil($n / $block) * $block);

        $lengths = [
            'bachelor-new' => $round($levels['bachelor']),
            'bachelor-returning' => $round($levels['bachelor']),
            'master-new' => $round($levels['master']),
            'master-returning' => $round($levels['master']),
            (string) config('study.unknown_stratum') => $round(max($block, (int) $this->option('unknown-slots'))),
        ];
        ksort($lengths);

        $rng = new Randomizer(new Mt19937((int) $seed));
        $sequences = [];
        foreach ($lengths as $stratum => $length) {
            $seq = [];
            while (count($seq) < $length) {
                array_push($seq, ...$rng->shuffleArray($arms));
            }
            $sequences[$stratum] = $seq;
        }

        $now = now();
        DB::transaction(function () use ($sequences, $now) {
            foreach ($sequences as $stratum => $seq) {
                $rows = [];
                foreach ($seq as $i => $arm) {
                    $rows[] = ['phase' => 'study', 'stratum' => $stratum, 'seq' => $i + 1, 'arm' => $arm,
                        'created_at' => $now, 'updated_at' => $now];
                }
                foreach (array_chunk($rows, 500) as $chunk) {
                    DB::table('allocation_slot')->insert($chunk);
                }
            }
        });

        $this->line('seed '.$seed);
        foreach ($sequences as $stratum => $seq) {
            $this->line(sprintf('%-19s %5d slots  sha256 %s', $stratum, count($seq), substr(self::fingerprint($seq), 0, 12)));
        }
        $this->info('Study sequence seeded. Record the seed and the fingerprints in the study log.');

        return self::SUCCESS;
    }

    /** sha256 of the arm sequence in seq order - the monitor recomputes it from the table. */
    public static function fingerprint(array $arms): string
    {
        return hash('sha256', implode(',', $arms));
    }
}
