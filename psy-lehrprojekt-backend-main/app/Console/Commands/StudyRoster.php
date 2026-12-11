<?php

namespace App\Console\Commands;

use App\Services\Allocator;
use App\Support\RosterHash;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Upserts one roster row: the stratum lookup used at allocation time.
 *
 * During the test phase this is how two logins cover the strata - the level is
 * a table row, not a property of the person, so the same uid is re-pointed
 * from bachelor to master between runs (prior use comes from the uid's own
 * history). The uid is stored only as its HMAC (App\Support\RosterHash).
 * Refused once the study is open, like study:roster-import.
 */
class StudyRoster extends Command
{
    protected $signature = 'study:roster {uid} {status : bachelor|master} {--provenance=test-phase}';

    protected $description = 'Set a uid\'s program level in the roster';

    public function handle(): int
    {
        $status = $this->argument('status');

        if (! in_array($status, ['bachelor', 'master'], true)) {
            $this->error('status must be bachelor or master');

            return self::FAILURE;
        }

        //the same rule as study:roster-import: once the study is open, a level
        //change would move a not-yet-allocated student between strata, and
        //nothing would record that it happened
        if (Allocator::state() === 'open') {
            $this->error('the study is open - refusing to change the roster');

            return self::FAILURE;
        }

        $uid = $this->argument('uid');

        try {
            $hash = RosterHash::of($uid);
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $values = [
            'status' => $status,
            'provenance' => $this->option('provenance'),
            'updated_at' => now(),
        ];

        //only stamp created_at on a genuine insert - re-pointing a uid between
        //runs should not look like a new roster entry
        if (! DB::table('roster')->where('uid_hash', $hash)->exists()) {
            $values['created_at'] = now();
        }

        DB::table('roster')->updateOrInsert(['uid_hash' => $hash], $values);

        $this->info($uid.' -> '.$status.' ('.substr($hash, 0, 8).')');

        return self::SUCCESS;
    }
}
