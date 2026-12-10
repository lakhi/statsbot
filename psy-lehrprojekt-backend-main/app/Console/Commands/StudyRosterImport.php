<?php

namespace App\Console\Commands;

use App\Services\Allocator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Replaces the whole roster from a file of `uid_hash,level` lines.
 *
 * The file is built OFF the server from the programme office's enrolment list
 * (HMAC-SHA256 of the normalised u:account ID under ROSTER_KEY, level from the
 * programme), so no u:account ID of a non-user ever reaches the pod. Prints
 * counts per level only.
 *
 * All or nothing: one transaction, and every line is validated before the
 * first row is touched. Refused once the study is open - changing the roster
 * mid-study would move students between strata after allocation began.
 */
class StudyRosterImport extends Command
{
    protected $signature = 'study:roster-import {file : CSV of uid_hash,level} {--provenance= : where the list came from, e.g. enrolment-2026-12-09}';

    protected $description = 'Replace the study roster from a hashed uid,level file';

    public function handle(): int
    {
        if (Allocator::state() === 'open') {
            $this->error('the study is open - refusing to change the roster');

            return self::FAILURE;
        }

        $provenance = (string) $this->option('provenance');
        if ($provenance === '') {
            $this->error('--provenance is required');

            return self::FAILURE;
        }

        $file = (string) $this->argument('file');
        if (! is_readable($file)) {
            $this->error("cannot read $file");

            return self::FAILURE;
        }

        $rows = [];
        $now = now();
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $n => $line) {
            $parts = array_map('trim', explode(',', $line));

            if ($n === 0 && strtolower($parts[0]) === 'uid_hash') {
                continue; // header
            }

            if (count($parts) !== 2 || ! preg_match('/^[0-9a-f]{64}$/', $parts[0]) || ! in_array($parts[1], ['bachelor', 'master'], true)) {
                $this->error('line '.($n + 1).' is not "uid_hash,bachelor|master" - nothing imported');

                return self::FAILURE;
            }

            if (isset($rows[$parts[0]])) {
                $this->error('line '.($n + 1).' repeats a hash - nothing imported');

                return self::FAILURE;
            }

            $rows[$parts[0]] = [
                'uid_hash' => $parts[0], 'status' => $parts[1], 'provenance' => $provenance,
                'created_at' => $now, 'updated_at' => $now,
            ];
        }

        if ($rows === []) {
            $this->error('the file holds no rows - nothing imported');

            return self::FAILURE;
        }

        DB::transaction(function () use ($rows) {
            DB::table('roster')->delete();
            foreach (array_chunk(array_values($rows), 500) as $chunk) {
                DB::table('roster')->insert($chunk);
            }
        });

        $counts = array_count_values(array_column($rows, 'status'));
        ksort($counts);
        foreach ($counts as $level => $n) {
            $this->line(sprintf('%-9s %d', $level, $n));
        }
        $this->info(count($rows).' roster rows imported ('.$provenance.').');

        return self::SUCCESS;
    }
}
